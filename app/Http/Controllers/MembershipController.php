<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\Membership;
use App\Models\Offer;
use App\Models\Student;
use App\Models\Teacher;
use App\Services\TeacherMembershipPaymentService;
use App\Support\OfferPercentages;
use App\Support\SchoolScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Spatie\Activitylog\Models\Activity;

class MembershipController extends Controller
{
    /**
     * Object-level scope for a membership, via its student.
     *
     * This controller had no SchoolScope call, no role check and no abort(403) anywhere.
     * A membership carries the `teachers` JSON array that drives every payout, so an
     * unscoped id let one school's staff re-point another school's membership at
     * themselves and then trigger a wallet credit from that student's real payment.
     */
    private function authorizeMembership(Membership $membership): void
    {
        $student = $membership->student;

        if (! $student) {
            SchoolScope::authorizeRole(['admin']);

            return;
        }

        SchoolScope::authorizeStudent($student);
    }

    /**
     * Scope-check a submitted membership payload: the student being enrolled, and every
     * teacher named on it.
     *
     * The teacher half is the important one. Nothing previously stopped a caller listing
     * an arbitrary teacher id — including one at another school — as the highest-earning
     * subject teacher on a membership, which is what turns a missing route guard into a
     * way to move money into your own wallet.
     */
    private function authorizeMembershipPayload(array $validated): void
    {
        SchoolScope::authorizeStudent(Student::findOrFail($validated['student_id']));

        $schoolIds = SchoolScope::schoolIdsFor();

        if ($schoolIds === null) {
            return; // admin
        }

        $teacherIds = collect($validated['teachers'] ?? [])
            ->pluck('teacherId')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique();

        if ($teacherIds->isEmpty()) {
            return;
        }

        $inScope = Teacher::whereIn('teachers.id', $teacherIds)
            ->whereHas('schools', fn ($s) => $s->whereIn('schools.id', $schoolIds))
            ->pluck('teachers.id')
            ->map(fn ($id) => (int) $id);

        if ($teacherIds->diff($inScope)->isNotEmpty()) {
            throw new \App\Exceptions\AccessDeniedException(
                "Un ou plusieurs enseignants sélectionnés n'appartiennent pas à votre établissement."
            );
        }
    }

    /**
     * Dropdown data for the create/edit membership forms.
     *
     * This replaces `Student::all()` + `Teacher::all()`, which were unscoped, unpaginated
     * and unprojected — every membership form shipped every student in the product to the
     * browser, including guardian phone numbers and the medical fields (hasDisease,
     * diseaseName, medication), plus every teacher. Cost grew with total students across
     * all schools, on a page that only ever needs a name and an id.
     *
     * Now: scoped to the caller's schools, and only the columns the picker renders.
     */
    private function pickerData(): array
    {
        $schoolIds = SchoolScope::schoolIdsFor();

        $students = Student::query()
            ->select(['id', 'firstName', 'lastName', 'schoolId', 'classId', 'levelId'])
            ->when($schoolIds !== null, fn ($q) => $q->whereIn('schoolId', $schoolIds))
            ->orderBy('firstName')
            ->get();

        $teachers = Teacher::query()
            ->select(['id', 'first_name', 'last_name', 'email', 'status'])
            ->when($schoolIds !== null, fn ($q) => $q->whereHas(
                'schools',
                fn ($s) => $s->whereIn('schools.id', $schoolIds)
            ))
            ->orderBy('first_name')
            ->get();

        return [
            'students' => $students,
            'offers' => Offer::with('subjects')->get(),
            'teachers' => $teachers,
        ];
    }

    /**
     * Display a listing of memberships.
     */
    public function index()
    {
        try {
            $memberships = Membership::withTrashed()->with(['student', 'offer', 'invoices'])->paginate(10);

            return Inertia::render('Menu/SingleStudentPage', [
                'memberships' => $memberships,
            ]);
        } catch (\Exception $e) {
            Log::error('Error listing memberships:', ['error' => $e->getMessage()]);

            return redirect()->back()->withErrors(['error' => 'An error occurred while loading memberships.']);
        }
    }

    /**
     * Show the form for creating a new membership.
     */
    public function create()
    {
        try {
            return Inertia::render('Memberships/Create', $this->pickerData());
        } catch (\Exception $e) {
            Log::error('Error preparing membership creation:', ['error' => $e->getMessage()]);

            return redirect()->back()->withErrors(['error' => 'An error occurred while preparing the membership form.']);
        }
    }

    /**
     * Store a newly created membership in the database.
     */
    public function store(Request $request)
    {
        DB::beginTransaction();

        try {
            // `teachers.*.teacherId` was `required|string` with no `exists:` rule and no
            // ownership check, and processTeacherPayment() then did Teacher::find() on it.
            // That was half of a wallet-fraud chain: name yourself on someone else's
            // membership, then trigger an invoice update to credit your own wallet from
            // their student's real payment. `exists:` makes the id real; the scope check
            // below makes it yours.
            $validated = $request->validate([
                'student_id' => 'required|integer|exists:students,id',
                'offer_id' => 'required|integer|exists:offers,id',
                'teachers' => 'required|array',
                'teachers.*.subject' => 'required|string',
                'teachers.*.teacherId' => 'required|integer|exists:teachers,id',
                'teachers.*.amount' => 'required|numeric|min:0',
            ]);

            $this->authorizeMembershipPayload($validated);

            // Create the membership record with payment_status set to 'pending'
            $membership = Membership::create([
                'student_id' => $validated['student_id'],
                'offer_id' => $validated['offer_id'],
                'teachers' => $validated['teachers'],
                'payment_status' => 'pending', // Add default payment status
                'is_active' => false, // Membership is inactive until paid
            ]);

            // Log the activity
            $this->logActivity('created', $membership, null, $membership->toArray());

            DB::commit();

            return redirect()->back()->with('success', 'Membership created successfully!');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error creating membership:', ['error' => $e->getMessage()]);

            return redirect()->back()->withErrors(['error' => 'An error occurred while processing your request.']);
        }
    }

    /**
     * Display the specified membership.
     */
    public function show($id)
    {
        $membership = Membership::withTrashed()->with(['student', 'offer', 'invoices'])->findOrFail($id);
        $this->authorizeMembership($membership);

        try {
            return Inertia::render('Memberships/Show', [
                'membership' => $membership,
            ]);
        } catch (\Exception $e) {
            Log::error('Error showing membership:', ['membership_id' => $id, 'error' => $e->getMessage()]);

            return redirect()->back()->withErrors(['error' => 'An error occurred while loading the membership.']);
        }
    }

    /**
     * Show the form for editing the specified membership.
     */
    public function edit($id)
    {
        $membership = Membership::withTrashed()->with('student')->findOrFail($id);
        $this->authorizeMembership($membership);

        try {
            return Inertia::render('Memberships/Edit', array_merge(
                ['membership' => $membership],
                $this->pickerData()
            ));
        } catch (\Exception $e) {
            Log::error('Error preparing membership edit:', ['membership_id' => $id, 'error' => $e->getMessage()]);

            return redirect()->back()->withErrors(['error' => 'An error occurred while loading the membership for editing.']);
        }
    }

    /**
     * Update the specified membership in the database.
     */
    public function update(Request $request, $id)
    {
        // See the note on the same rules in store() — this is the endpoint the
        // wallet-fraud chain actually used.
        $baseRules = [
            'student_id' => 'required|integer|exists:students,id',
            'offer_id' => 'required|integer|exists:offers,id',
            'teachers' => 'required|array',
            'teachers.*.subject' => 'required|string',
            'teachers.*.teacherId' => 'required|integer|exists:teachers,id',
            'teachers.*.amount' => 'required|numeric|min:0',
        ];

        // The confirm resubmission carries the money payload nested under `payload`
        // (the preview request saved nothing), so validate the EFFECTIVE source.
        // Unknown keys are ignored, exactly like $request->validate() does.
        $confirmed = $request->boolean('confirm_teachers_change');
        $validated = Validator::make(
            $confirmed ? $request->input('payload', []) : $request->all(),
            $baseRules
        )->validate();

        // Find the membership (including deleted ones)
        $membership = Membership::withTrashed()->with('student')->findOrFail($id);

        // Both ends: the membership you are editing, and the payload you are
        // editing it into. Checking only one lets you walk a record out of scope.
        $this->authorizeMembership($membership);
        $this->authorizeMembershipPayload($validated);

        // The edit changes teachers only, once the membership has an invoice (Dec
        // 2026, the clients' own workflow). Every invoice keeps its own offer_id and
        // the DB triggers `check_offer_consistency_before_*` require it to match the
        // membership's: switching the membership's offer made every later edit of
        // its old invoices fail. A new offer = delete the membership (its finished
        // invoices stay as history) and create a new one.
        if ((int) $membership->offer_id !== (int) $validated['offer_id'] && $membership->invoices()->exists()) {
            return redirect()->back()->with('payment_notice', \App\Support\PaymentNotice::error(
                'Offre non modifiable',
                ['Cette adhésion a déjà des factures : son offre ne peut plus changer. Pour changer d’offre, supprimez l’adhésion puis créez-en une nouvelle avec la nouvelle offre. La modification sert uniquement à changer les enseignants.']
            )->toArray());
        }

        // Hard block, before any transaction: every teacher's subject must exist in
        // the NEW offer. The form rebuilds its rows from the selected offer and
        // back-fills old teacher ids by index, so changing the offer silently
        // carries stale subjects along — prod invoice 7027 billed a French teacher
        // on a MATH+PC+SVT offer. Block naming the subjects; never auto-strip,
        // because silent removal is the same bug class. Shown as a dialog because
        // this form never renders the validation error bag.
        $offer = Offer::findOrFail($validated['offer_id']);
        $unknownSubjects = \App\Services\TeacherMembershipPaymentService::unknownOfferSubjects($offer, $validated['teachers']);

        if ($unknownSubjects !== []) {
            return redirect()->back()->with('payment_notice', \App\Support\PaymentNotice::error(
                'Enseignant sans matière dans l\'offre',
                ['Les matières suivantes n\'existent pas dans l\'offre « '.$offer->offer_name.' » : '.implode(', ', $unknownSubjects).'. Corrigez les enseignants avant d\'enregistrer.']
            )->toArray())->withInput();
        }

        DB::beginTransaction();

        try {
            // Log the incoming request data
            Log::info('Update Membership Request:', $request->all());

            // Capture old data before update
            $oldData = $membership->toArray();

            $paymentService = new TeacherMembershipPaymentService;
            $teachersChanged = self::membershipTeachersChanged($membership, $validated);

            // Paid-money gate, keyed on invoices — never on payment_status. The
            // status flips to `expired` when end dates pass while paid records
            // and queues stay live; gating on it let teacher swaps on expired
            // memberships skip the reversal, the dialog and the reprocess, and
            // the cron kept paying whoever was removed.
            $hasPaidMoney = $membership->invoices()
                ->where(function ($query) {
                    $query->where('amountPaid', '>', 0)
                        ->orWhereHas('teacherMembershipPayments', function ($q) {
                            $q->where('is_active', true)
                                ->where('total_paid_to_teacher', '>', 0);
                        });
                })
                ->exists();

            $reversal = TeacherMembershipPaymentService::emptyReversalOutcome();
            $mode = $request->input('change_mode');
            $moneyPath = $teachersChanged && $hasPaidMoney;

            // A confirm without a valid mode is treated as unconfirmed: the choice
            // dialog is shown again rather than guessing which kind of change it is.
            $confirmed = $confirmed && in_array($mode, TeacherMembershipPaymentService::changeModes(), true);

            if ($moneyPath && ! $confirmed) {
                // Step 1 — ask. Both kinds of change (correction / from this month)
                // are RUN for real inside savepoints, measured on the ledger and
                // rolled back, so the dialog states exactly what each button will do.
                // Step 0 of the guard: edits that change no teacher, offer or student
                // never get here — even a typo fix used to reverse and re-credit
                // every invoice.
                $impacts = [];

                foreach (TeacherMembershipPaymentService::changeModes() as $candidate) {
                    $impacts[$candidate] = \App\Support\WalletImpact::simulate(
                        fn () => $this->applyMembershipChange(
                            Membership::withTrashed()->findOrFail($membership->id),
                            $validated,
                            $candidate,
                            new TeacherMembershipPaymentService
                        )
                    );
                }

                DB::rollBack();

                $movesMoney = array_filter($impacts, fn ($impact) => \App\Support\WalletImpact::movesMoney($impact)) !== [];

                if ($movesMoney) {
                    return redirect()->back()->with('payment_notice', \App\Support\PaymentNotice::chooseMembershipChange(
                        $impacts,
                        $membership->id,
                        [
                            'student_id' => $validated['student_id'],
                            'offer_id' => $validated['offer_id'],
                            'teachers' => array_values($validated['teachers']),
                        ]
                    )->toArray())->withInput();
                }

                // Nothing would move (no invoices, or nothing paid yet): fall
                // through to the plain save below, no dialog.
                DB::beginTransaction();
                $moneyPath = false;
            }

            if ($moneyPath) {
                // Step 2 — the confirmed change, in the chosen mode, inside the
                // surrounding transaction: a failure rolls the whole edit back
                // rather than committing re-pointed teachers with taken money.
                $impact = \App\Support\WalletImpact::measure(
                    fn () => $this->applyMembershipChange($membership, $validated, $mode, $paymentService),
                    $reversal
                );

                \App\Support\WalletImpact::logConfirmation($membership, $impact, 'membership.update', $mode);

                Log::info('Membership teacher change confirmed and executed', [
                    'membership_id' => $membership->id,
                    'confirmed_by' => auth()->id(),
                    'mode' => $mode,
                    'total_reversed' => $reversal['total_reversed'] ?? 0,
                    'debited' => $impact['debited'],
                    'credited' => $impact['credited'],
                ]);
            } else {
                $membership->update([
                    'student_id' => $validated['student_id'],
                    'offer_id' => $validated['offer_id'],
                    'teachers' => $validated['teachers'],
                ]);
            }

            // Log the activity
            $this->logActivity('updated', $membership, $oldData, $membership->toArray());

            DB::commit();

            // A confirmed swap reversed AND re-credited wallets; the plain text says
            // so, or the post-save "repris" dialog reads as money taken and kept.
            $feedback = $moneyPath
                ? 'Adhésion mise à jour. Les portefeuilles des enseignants ont été recalculés.'
                : 'Adhésion mise à jour.';

            $redirect = redirect()->back()->with('success', $feedback);

            // The amounts were shown and confirmed before saving; what still needs a
            // dialog afterwards is what needs a human: money left on inactive rows,
            // or a debt recorded on a wallet that no longer held the money.
            $needsAttention = ($reversal['blocked'] ?? []) !== [] || ($reversal['debt'] ?? 0) > 0;
            $notice = $needsAttention
                ? \App\Support\PaymentNotice::fromReversal($reversal, 'Adhésion mise à jour — à vérifier')
                : null;

            return $notice
                ? $redirect->with('payment_notice', $notice->toArray())
                : $redirect;
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error updating membership:', ['error' => $e->getMessage()]);

            return redirect()->back()->withErrors([
                'error' => "L'adhésion n'a pas pu être mise à jour. Aucune modification n'a été enregistrée, "
                    .'et les portefeuilles des enseignants sont inchangés.',
            ]);
        }
    }

    /**
     * Remove the specified membership from the database.
     */
    public function destroy($id)
    {
        $membership = Membership::withTrashed()->with('student')->findOrFail($id);
        $this->authorizeMembership($membership);

        // Deleting twice must not log twice.
        if ($membership->trashed()) {
            return redirect()->back()->withErrors(['error' => 'Adhésion déjà supprimée.']);
        }

        // Two kinds of paid invoice (Dec 2026, no claw-back deadline):
        //  - RUNNING (covers this month or later): blocks. Deactivating the payout
        //    rows WITHOUT reversing the wallets and deleting the invoice afterwards
        //    finds no ACTIVE record left to reverse, so the claw-back silently never
        //    happens. Each one is deleted first, through its own confirmation.
        //  - FINISHED (every month is over): the delete goes through. The teachers
        //    taught those months and keep the money; their rows are frozen, no
        //    wallet moves, the invoices stay as history. This is how assistants
        //    change a student's offer: delete the membership, create a new one
        //    (the edit form only changes teachers — see update()).
        $block = $this->membershipDeleteBlock($membership, false);

        if ($block !== null) {
            return redirect()->back()->with('payment_notice', $block);
        }

        DB::beginTransaction();

        try {
            // Re-check under row locks inside the transaction: a payment landing
            // between the pre-check above and the commit would otherwise be
            // credited to a record this delete is about to deactivate — the same
            // leak through concurrency instead of ordering.
            $block = $this->membershipDeleteBlock($membership, true);

            if ($block !== null) {
                DB::rollBack();

                return redirect()->back()->with('payment_notice', $block);
            }

            // Finished paid invoices: teachers keep the money, rows are frozen.
            $kept = $this->finishedDeleteContext($membership);

            if ($kept !== null) {
                $kept['rows'] = (new TeacherMembershipPaymentService)->freezeFinishedPayouts($membership);
                $kept['kept_total'] = round(array_sum(array_column($kept['rows'], 'kept')), 2);

                $this->logActivity('deleted', $membership, $membership->toArray(), null, ['finished_delete' => [
                    'membership_id' => $membership->id,
                    'invoices' => $kept['invoices'],
                    'rows_kept' => array_map(fn ($row) => [
                        'record_id' => $row['record_id'],
                        'teacher_id' => $row['teacher_id'],
                        'invoice_id' => $row['invoice_id'],
                        'kept' => $row['kept'],
                    ], $kept['rows']),
                ]]);

                $membership->delete();

                DB::commit();

                return redirect()->back()
                    ->with('success', 'Adhésion supprimée.')
                    ->with('payment_notice', \App\Support\PaymentNotice::fromFinishedMembershipDelete($kept)->toArray());
            }

            // Log the activity before deletion
            $this->logActivity('deleted', $membership, $membership->toArray(), null);

            // Only deactivate teacher payment records if the membership was paid
            // (but don't reverse wallet payments - that only happens when invoices are deleted)
            if ($membership->payment_status === 'paid') {
                // Deactivate teacher payment records
                \App\Models\TeacherMembershipPayment::where('membership_id', $membership->id)
                    ->where('is_active', true)
                    ->update(['is_active' => false]);
            }

            // Delete the membership
            $membership->delete();

            DB::commit();

            return redirect()->back()->with('success', 'Adhésion supprimée.');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error deleting membership:', ['error' => $e->getMessage()]);

            return redirect()->back()->withErrors(['error' => 'An error occurred while deleting the membership.']);
        }
    }

    /**
     * Block-or-null for deleting a membership that still holds teacher money.
     *
     * Two signals, because invoice totals and payout rows provably diverge on
     * prod (amounts edited down after payment, NULL totals, trashed invoices
     * with live paid records): live invoices showing paid money, OR active
     * payout records still holding paid money. Either one blocks.
     *
     * With $lock the reads take row locks for the in-transaction re-check.
     *
     * @return array<string, mixed>|null ready-to-flash payment_notice payload
     */
    private function membershipDeleteBlock(Membership $membership, bool $lock): ?array
    {
        if ($lock) {
            // Serialize against concurrent billing: lock the parent (invoice
            // store/update both touch it) plus every invoice and active payout
            // row, then judge paid-ness in PHP. Locks scoped to the paid-only
            // predicate would miss a 0→paid flip or a fresh insert landing
            // inside the re-check→deactivate window.
            Membership::whereKey($membership->id)->lockForUpdate()->first();

            $liveInvoices = $membership->invoices()->lockForUpdate()->get();
            $paidRows = \App\Models\TeacherMembershipPayment::where('membership_id', $membership->id)
                ->where('is_active', true)
                ->lockForUpdate()
                ->get()
                ->filter(fn ($record) => round((float) ($record->total_paid_to_teacher ?? 0), 2) > 0)
                ->values();
        } else {
            $liveInvoices = $membership->invoices()->get();
            $paidRows = \App\Models\TeacherMembershipPayment::where('membership_id', $membership->id)
                ->where('is_active', true)
                ->get()
                ->filter(fn ($record) => round((float) ($record->total_paid_to_teacher ?? 0), 2) > 0)
                ->values();
        }

        $livePaidInvoices = $liveInvoices
            ->filter(fn ($invoice) => round((float) ($invoice->amountPaid ?? 0), 2) > 0)
            ->values();

        // Finished paid invoices never block: the teachers keep that money and
        // destroy() freezes their rows. What blocks is a paid invoice still
        // running, or a paid row that is not on a finished paid invoice (a
        // stranded row on a trashed invoice, a row on an edited-down zero invoice).
        $runningPaid = $livePaidInvoices
            ->filter(fn ($invoice) => TeacherMembershipPaymentService::isRunning($invoice))
            ->values();

        $finishedIds = $livePaidInvoices
            ->reject(fn ($invoice) => TeacherMembershipPaymentService::isRunning($invoice))
            ->map(fn ($invoice) => (int) $invoice->id)
            ->all();

        $stranded = $paidRows->reject(fn ($record) => in_array((int) $record->invoice_id, $finishedIds, true));

        if ($runningPaid->isEmpty() && $stranded->isEmpty()) {
            return null;
        }

        $details = $livePaidInvoices->map(fn ($invoice) => [
            'label' => 'Facture n°'.$invoice->id,
            'value' => number_format((float) $invoice->amountPaid, 2, ',', ' ').' DH payés',
            'note' => TeacherMembershipPaymentService::isRunning($invoice)
                ? 'À supprimer d’abord (mois en cours)'
                : 'Conservée (mois terminés)',
        ])->all();

        $messages = $runningPaid->isNotEmpty()
            ? ['Cette adhésion porte '.$runningPaid->count().' facture(s) payée(s) pour le mois en cours ou à venir. Supprimez ces factures d’abord (la reprise sur le portefeuille des enseignants vous sera demandée à ce moment-là), puis supprimez l’adhésion. Les factures des mois terminés sont conservées : les enseignants gardent ce qui leur a été versé.']
            : ['Des versements déjà effectués aux enseignants restent liés à cette adhésion (factures annulées ou montants ajustés). Régularisez-les manuellement avant de supprimer l’adhésion.'];

        return \App\Support\PaymentNotice::error(
            'Adhésion non supprimée : de l’argent enseignant est en jeu',
            $messages,
            $details
        )->toArray();
    }

    /**
     * The finished paid invoices a membership delete keeps as history, or null
     * when nothing paid is left (the plain delete path). Only reached after
     * membershipDeleteBlock() passed, so every paid invoice here is finished.
     *
     * @return array{invoices: array<int, array<string, mixed>>}|null
     */
    private function finishedDeleteContext(Membership $membership): ?array
    {
        $invoices = $membership->invoices()->lockForUpdate()->get()
            ->filter(fn ($invoice) => round((float) ($invoice->amountPaid ?? 0), 2) > 0)
            ->map(fn ($invoice) => [
                'id' => $invoice->id,
                'amount_paid' => round((float) $invoice->amountPaid, 2),
            ])
            ->values()
            ->all();

        $hasPaidRows = \App\Models\TeacherMembershipPayment::where('membership_id', $membership->id)
            ->where('is_active', true)
            ->lockForUpdate()
            ->get()
            ->contains(fn ($record) => round((float) ($record->total_paid_to_teacher ?? 0), 2) > 0);

        if ($invoices === [] && ! $hasPaidRows) {
            return null;
        }

        return ['invoices' => $invoices];
    }

    /**
     * Whether a membership save changes who teaches what.
     *
     * Compares teacher SETS (id + subject) plus the offer and student links. Row
     * amounts are excluded on purpose: the form resubmits float dust
     * (49.999998999999995) and the commission math never reads those amounts.
     * Anything this returns false for skips the money path entirely.
     */
    private static function membershipTeachersChanged(Membership $membership, array $validated): bool
    {
        $normalise = fn ($list) => collect(is_array($list) ? $list : [])
            ->map(fn ($t) => (string) (is_array($t) ? ($t['teacherId'] ?? '') : '')
                .'|'.OfferPercentages::normalise((string) (is_array($t) ? ($t['subject'] ?? '') : '')))
            ->sort()
            ->values()
            ->all();

        return $normalise($membership->teachers ?? []) !== $normalise($validated['teachers'] ?? [])
            || (int) $membership->offer_id !== (int) ($validated['offer_id'] ?? 0)
            || (int) $membership->student_id !== (int) ($validated['student_id'] ?? 0);
    }

    /**
     * The money half of a membership edit that changes teachers, the offer or the
     * student, in the chosen mode (TeacherMembershipPaymentService::CHANGE_*).
     *
     *  1. Reverse the teacher pay of every invoice the mode covers — all of them for a
     *     correction, only the running ones for a change from this month. Removed
     *     teachers give their money back (as a debt when already paid out); kept
     *     teachers are taken and re-credited in step 3, so they net to zero.
     *  2. Point the membership at the new teachers/offer.
     *  3. Reprocess exactly those invoices against the new teacher list: kept teachers
     *     are reactivated and healed, added teachers are paid, removed teachers stay
     *     dead. Finished invoices a from-now change left alone are not touched at all.
     *
     * Used twice per edit: inside a rolled-back savepoint to show the dialog, and for
     * real once confirmed — the dialog and the action are the same code.
     *
     * @return array<string, mixed> the merged reversal outcome
     */
    private function applyMembershipChange(Membership $membership, array $validated, string $mode, TeacherMembershipPaymentService $paymentService): array
    {
        $reversal = TeacherMembershipPaymentService::emptyReversalOutcome();
        $blockedInvoiceIds = [];

        $invoices = TeacherMembershipPaymentService::invoicesForChange($membership, $mode);
        $recoverKeys = TeacherMembershipPaymentService::removedTeacherKeys(
            is_array($membership->teachers) ? $membership->teachers : [],
            $validated['teachers']
        );

        foreach ($invoices as $invoice) {
            // $clearQueue = false: the queue describes the schedule, not the
            // money. Wiping it here strands kept teachers' future months
            // with no error anywhere; reprocess rebuilds from the preserved
            // queue instead. Destroy (invoice gone) still clears.
            $outcome = $paymentService->reverseInvoicePayments($invoice, null, false, $recoverKeys);

            $reversal['applied'] = array_merge($reversal['applied'], $outcome['applied']);
            $reversal['blocked'] = array_merge($reversal['blocked'], $outcome['blocked']);
            $reversal['skipped'] = array_merge($reversal['skipped'], $outcome['skipped'] ?? []);
            $reversal['messages'] = array_merge($reversal['messages'], $outcome['messages']);
            $reversal['total_reversed'] += $outcome['total_reversed'];
            $reversal['debt'] += $outcome['debt'] ?? 0;

            // A reversal that took nothing and left money blocked (inactive rows
            // holding money) has nothing to heal: excluded from reprocessing.
            if (($outcome['applied'] ?? []) === [] && $outcome['blocked'] !== []) {
                $blockedInvoiceIds[] = $invoice->id;
            }
        }

        $reversal['total_reversed'] = round($reversal['total_reversed'], 2);
        $reversal['debt'] = round($reversal['debt'], 2);
        $reversal['reversed'] = $reversal['total_reversed'] > 0;
        $reversal['messages'] = array_values(array_unique($reversal['messages']));

        // Records still active on an invoice that no longer exists (trashed): no
        // reversal can reach them, and leaving them active would double-count on
        // the next payout run. Records of LIVE invoices a from-now change left
        // alone stay active — they belong to the teacher who taught those months.
        $liveInvoiceIds = $membership->invoices()->pluck('id')->all();

        \App\Models\TeacherMembershipPayment::where('membership_id', $membership->id)
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('invoice_id')->orWhereNotIn('invoice_id', $liveInvoiceIds ?: [0]))
            ->update(['is_active' => false]);

        $membership->update([
            'student_id' => $validated['student_id'],
            'offer_id' => $validated['offer_id'],
            'teachers' => $validated['teachers'],
        ]);

        $reprocess = $paymentService->reprocessMembershipInvoices(
            $membership,
            $blockedInvoiceIds,
            $invoices->pluck('id')->all()
        );

        if (! ($reprocess['success'] ?? false)) {
            throw new \RuntimeException(
                'Le recalcul des paiements enseignants a échoué après la mise à jour. Aucune modification n\'a été enregistrée.'
            );
        }

        return $reversal;
    }

    /**
     * Log activity for a model.
     */
    protected function logActivity($action, $model, $oldData = null, $newData = null, array $extraDeletedData = [])
    {
        $description = ucfirst($action).' '.class_basename($model).' ('.$model->id.')';
        $tableName = $model->getTable();

        // Define the properties to log
        $properties = [
            'TargetName' => $model->student->firstName.' '.$model->student->lastName, // Name of the target student
            'action' => $action, // Type of action (created, updated, deleted)
            'table' => $tableName, // Table where the action occurred
            'user' => Auth::user()->name, // User who performed the action
        ];

        // For updates, show only the changed fields
        if ($action === 'updated' && $oldData && $newData) {
            $changedFields = [];
            foreach ($newData as $key => $value) {
                if ($oldData[$key] !== $value) {
                    $changedFields[$key] = [
                        'old' => $oldData[$key],
                        'new' => $value,
                    ];
                }
            }
            $properties['changed_fields'] = $changedFields;
        }

        // For creations, show only the key fields
        if ($action === 'created') {
            $properties['new_data'] = [
                'student_id' => $model->student_id,
                'offer_id' => $model->offer_id,
                'teachers' => $model->teachers,
            ];
        }

        // For deletions, show the key fields of the deleted entity
        if ($action === 'deleted') {
            $properties['deleted_data'] = [
                'student_id' => $oldData['student_id'],
                'offer_id' => $oldData['offer_id'],
                'teachers' => $oldData['teachers'],
            ];
        }

        // Tombstones (e.g. settled_delete) live top-level so they stay queryable
        // without digging through the entity snapshot.
        $properties += $extraDeletedData;

        // Log the activity
        activity()
            ->causedBy(Auth::user())
            ->performedOn($model)
            ->withProperties($properties)
            ->log($description);
    }
}
