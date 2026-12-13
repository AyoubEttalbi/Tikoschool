<?php

namespace App\Support;

use App\Services\TeacherMembershipPaymentService;

/**
 * A message about the MONEY side of an action, on its way to a dialog the user must read.
 *
 * WHY THIS IS NOT JUST `with('error', ...)`
 * -----------------------------------------
 * The existing flash channel carries one string and the pages render it as a thin banner —
 * easy to miss, and gone on the next navigation. These notices say things like "deleting
 * this invoice takes 240 DH back from Majid's wallet": a consequence the user has to
 * confirm before it happens. That needs a dialog they dismiss, and a per-teacher
 * breakdown a single string cannot carry.
 *
 * Flashed under `payment_notice` and shared to Inertia as `flash.payment`, where
 * PaymentNoticeDialog renders it. One channel, so every controller that touches teacher
 * money reports the same way.
 */
class PaymentNotice
{
    public const TONE_SUCCESS = 'success';

    public const TONE_WARNING = 'warning';

    public const TONE_ERROR = 'error';

    /**
     * Shown to the ADMIN, under the per-teacher table.
     *
     * Addressed to the person who can see the payroll, not the person who cannot. Telling an
     * assistant that a detail exists but is hidden from them is noise: it is not something
     * they can act on, and it invites them to go asking for it. Telling the admin that the
     * figures on their screen are theirs alone is a fact they need before they read them out
     * to somebody standing next to them.
     */
    public const ADMIN_ONLY_NOTE = 'Ce détail n\'est visible que par vous.';

    /**
     * @param  array<int, string>  $messages
     * @param  array<int, array{label: string, value: string, note?: string}>  $details
     * @param  array<int, array{label: string, url: string, method: string, style: string, data?: array<string, mixed>}>  $actions
     */
    private function __construct(
        private readonly string $tone,
        private readonly string $title,
        private readonly array $messages,
        private readonly array $details = [],
        private readonly array $actions = [],
        private readonly ?string $adminOnlyNote = null,
    ) {}

    /**
     * May the current user see what each individual teacher earns?
     *
     * Per-teacher commissions are payroll. An assistant needs to know that a deletion could
     * not claw money back — that changes what they do next — but not who is paid how much,
     * which is none of their business and is visible on no other screen they can reach.
     */
    private static function canSeeTeacherAmounts(): bool
    {
        return auth()->user()?->role === 'admin';
    }

    /** @param array<int, string> $messages */
    public static function warning(string $title, array $messages, array $details = []): self
    {
        return new self(self::TONE_WARNING, $title, $messages, $details);
    }

    /** @param array<int, string> $messages */
    public static function error(string $title, array $messages, array $details = []): self
    {
        return new self(self::TONE_ERROR, $title, $messages, $details);
    }

    /** @param array<int, string> $messages */
    public static function success(string $title, array $messages, array $details = []): self
    {
        return new self(self::TONE_SUCCESS, $title, $messages, $details);
    }

    /**
     * Build the notice for a completed invoice deletion.
     *
     * Takes the outcome array from TeacherMembershipPaymentService::reverseInvoicePayments().
     * Returns null when the deletion had no effect worth interrupting the user for — an
     * unpaid invoice claws nothing back and needs no dialog.
     *
     * @param  array<string, mixed>  $outcome
     */
    public static function fromReversal(array $outcome, ?string $title = null): ?self
    {
        $blocked = $outcome['blocked'] ?? [];
        $applied = $outcome['applied'] ?? [];
        $skipped = $outcome['skipped'] ?? [];

        if ($blocked === [] && $applied === [] && $skipped === []) {
            return null;
        }

        // Anything the teacher keeps is the headline; a clean claw-back is just confirmation.
        $tone = $blocked === [] ? self::TONE_SUCCESS : self::TONE_WARNING;
        $admin = self::canSeeTeacherAmounts();

        $details = $admin ? self::breakdown($applied, $blocked, $skipped) : [];

        return new self(
            $tone,
            $title ?? ($blocked === [] ? 'Facture supprimée' : 'Facture supprimée — action requise'),
            self::reversalSummary($outcome),
            $details,
            [],
            $details === [] ? null : self::ADMIN_ONLY_NOTE,
        );
    }

    /**
     * The outcome in at most three short lines.
     *
     * Carries no per-teacher figures at any role — those live in the table, which only
     * admins receive. Two separate versions of this prose used to exist, one splicing names
     * and amounts mid-sentence and one without, and the detailed one restated in words every
     * figure the table underneath it was already showing.
     *
     * @param  array<string, mixed>  $outcome
     * @return array<int, string>
     */
    private static function reversalSummary(array $outcome): array
    {
        $messages = [];
        $blocked = $outcome['blocked'] ?? [];

        if (array_filter($blocked, fn ($r) => ($r['reason'] ?? '') === 'record_inactive') !== []) {
            $messages[] = 'Des versements déjà désactivés restent liés à cette facture : régularisez-les à la main.';
        }

        if (array_filter($blocked, fn ($r) => ($r['reason'] ?? '') === 'wallet_insufficient') !== []) {
            $messages[] = 'Un solde n\'a pas permis de tout reprendre.';
        }

        if (($outcome['debt'] ?? 0) > 0) {
            $messages[] = 'Une partie avait déjà été versée à l\'enseignant : elle est enregistrée comme dette, déduite de ses prochains gains.';
        }

        if (($outcome['total_reversed'] ?? 0) > 0) {
            // The figure is withheld from non-admins on purpose. It is a total, but on a
            // single-teacher invoice a total IS that teacher's commission.
            $messages[] = self::canSeeTeacherAmounts()
                ? number_format((float) $outcome['total_reversed'], 2, ',', ' ').' DH repris des portefeuilles.'
                : 'Les montants ont été repris des portefeuilles.';
        }

        if (($outcome['skipped'] ?? []) !== [] && ($outcome['total_reversed'] ?? 0) <= 0) {
            $messages[] = 'Certains montants avaient déjà été repris : aucun nouveau mouvement.';
        }

        return $messages;
    }

    /**
     * Warn that a student with the same normalized name may already exist.
     *
     * Warn-only, never a block: homonyms and corrections legitimately collide.
     * Each candidate links straight to its record (trashed ones get no link —
     * the student page 404s on trashed rows). The confirm action resubmits the
     * full payload plus the flag, so the server re-validates from scratch.
     *
     * @param  \Illuminate\Support\Collection<int, \App\Models\Student>  $candidates
     */
    public static function duplicateStudents($candidates, string $url, string $method, array $payload, bool $isUpdate, bool $photoDropped = false): self
    {
        $details = [];

        foreach ($candidates as $candidate) {
            $place = trim(
                ($candidate->level?->name ?? '').' / '.($candidate->class?->name ?? ''),
                ' /'
            );
            $trashed = $candidate->trashed();

            $details[] = [
                'label' => trim($candidate->firstName.' '.$candidate->lastName),
                'value' => $place !== '' ? $place : '—',
                'note' => $trashed ? 'Supprimé' : 'Doublon probable',
                'url' => $trashed ? null : "/students/{$candidate->id}",
            ];
        }

        $messages = [
            'Un élève au même nom (sans tenir compte de la casse, des accents ni des espaces) existe déjà. Ouvrez sa fiche pour vérifier avant de continuer.',
        ];

        if ($photoDropped) {
            $messages[] = "La photo de profil n'a pas été conservée : ré-ajoutez-la via Modifier.";
        }

        return new self(
            self::TONE_WARNING,
            'Cet élève existe peut-être déjà ?',
            $messages,
            $details,
            [[
                'label' => $isUpdate ? 'Modifier quand même' : 'Créer quand même',
                'url' => $url,
                'method' => $method,
                'style' => 'primary',
                // Echoed back so the server knows the warning was shown and
                // accepted — same pattern as the invoice confirm actions.
                // array_merge (not union): a replayed false must not win.
                'data' => array_merge($payload, ['confirm_duplicate' => true]),
            ]],
        );
    }

    /**
     * Per-teacher rows. Admin only — this is payroll.
     *
     * @param  array<int, array<string, mixed>>  $applied
     * @param  array<int, array<string, mixed>>  $blocked
     * @param  array<int, array<string, mixed>>  $skipped
     * @return array<int, array{label: string, value: string, note: string}>
     */
    private static function breakdown(array $applied, array $blocked, array $skipped = []): array
    {
        $rows = [];

        foreach ($applied as $row) {
            $rows[] = [
                'label' => trim(($row['teacher_name'] ?? '').' — '.($row['subject'] ?? '')),
                'value' => number_format((float) $row['amount'], 2, ',', ' ').' DH',
                'note' => 'Repris du portefeuille',
            ];
        }

        foreach ($blocked as $row) {
            $rows[] = [
                'label' => trim(($row['teacher_name'] ?? '').' — '.($row['subject'] ?? '')),
                'value' => number_format((float) $row['amount'], 2, ',', ' ').' DH',
                'note' => self::blockNote((string) ($row['reason'] ?? '')),
            ];
        }

        foreach ($skipped as $row) {
            $rows[] = [
                'label' => trim(($row['teacher_name'] ?? '').' — '.($row['subject'] ?? '')),
                'value' => number_format((float) $row['amount'], 2, ',', ' ').' DH',
                'note' => self::blockNote((string) ($row['reason'] ?? '')),
            ];
        }

        return $rows;
    }

    /** Recorded with the confirmation (WalletImpact::auditTrail) — said up front. */
    /**
     * Membership deleted while it still had paid invoices for FINISHED months:
     * the teachers keep that money (no wallet moved), the invoices stay as
     * history. Invoice totals are cashier data, visible to every role; the
     * per-teacher kept amounts are payroll, admin only.
     */
    public static function fromFinishedMembershipDelete(array $kept): self
    {
        $admin = self::canSeeTeacherAmounts();

        $details = [];
        foreach ($kept['invoices'] ?? [] as $invoice) {
            $details[] = [
                'label' => 'Facture n°'.$invoice['id'],
                'value' => number_format((float) $invoice['amount_paid'], 2, ',', ' ').' DH payés',
                'note' => 'Conservée (mois terminés)',
            ];
        }

        if ($admin) {
            foreach ($kept['rows'] ?? [] as $row) {
                if (round((float) ($row['kept'] ?? 0), 2) <= 0) {
                    continue;
                }
                $details[] = [
                    'label' => trim(($row['teacher_name'] ?? '').' — '.($row['subject'] ?? '')),
                    'value' => number_format((float) $row['kept'], 2, ',', ' ').' DH',
                    'note' => 'Gardé par l’enseignant',
                ];
            }
        }

        return new self(
            self::TONE_SUCCESS,
            'Adhésion supprimée',
            [
                'Les factures des mois terminés sont conservées comme historique : les enseignants gardent ce qui leur a été versé, aucun portefeuille n’a changé.',
                'Pour changer d’offre, créez maintenant la nouvelle adhésion.',
            ],
            $details,
            [],
            $admin && ($kept['rows'] ?? []) !== [] ? self::ADMIN_ONLY_NOTE : null,
        );
    }

    public const RESPONSIBILITY_LINE = 'En confirmant, cette action est enregistrée à votre nom.';

    /**
     * Ask before an action that takes money out of teacher wallets.
     *
     * The request that produced this saved NOTHING: the action was simulated
     * (App\Support\WalletImpact) and rolled back, so the figures are exactly what
     * confirming will do. The confirm action resubmits the same request with a flag.
     *
     * The ADMIN sees every teacher with the amount and the balance it leaves. The
     * ASSISTANT sees only the NAMES of the teachers whose wallet is debited — never
     * an amount (payroll) — and is told the confirmation is recorded in their name.
     *
     * @param  array<int, string>  $intro  what the action is, in a line or two
     * @param  array{teachers: array<int, array<string, mixed>>, debited: float, credited: float}  $impact
     * @param  array{label: string, url: string, method: string, data: array<string, mixed>, style?: string}  $action
     */
    public static function confirmWalletDebit(string $title, array $intro, array $impact, array $action): self
    {
        $admin = self::canSeeTeacherAmounts();

        $messages = array_merge($intro, self::impactLines($impact, $admin));
        $messages[] = self::RESPONSIBILITY_LINE;

        $details = $admin ? self::impactDetails($impact) : [];

        return new self(
            self::TONE_WARNING,
            $title,
            $messages,
            $details,
            [$action + ['style' => 'danger']],
            $details === [] ? null : self::ADMIN_ONLY_NOTE,
        );
    }

    /**
     * Ask what KIND of membership change this is, before any money moves.
     *
     * Changing a teacher (or the offer) is either a CORRECTION of a mistake — the
     * wrong teacher gives back every month — or a real change FROM THIS MONTH — the
     * old teacher keeps the months they taught. The system cannot tell them apart, so
     * the person saving chooses; each button carries its own mode.
     *
     * Both outcomes were simulated, so each option states what it will do. When both
     * modes do the same thing (only running invoices exist) there is no choice to
     * make and a single confirm button is offered.
     *
     * @param  array<string, array{teachers: array<int, array<string, mixed>>, debited: float, credited: float}>  $impacts  keyed by mode
     * @param  array<string, mixed>  $payload  validated student_id / offer_id / teachers to resubmit
     */
    public static function chooseMembershipChange(array $impacts, int $membershipId, array $payload): self
    {
        $admin = self::canSeeTeacherAmounts();
        $correction = $impacts[TeacherMembershipPaymentService::CHANGE_CORRECTION];
        $fromNow = $impacts[TeacherMembershipPaymentService::CHANGE_FROM_NOW];

        $action = fn (string $label, string $mode, string $style) => [
            'label' => $label,
            'url' => "/memberships/{$membershipId}",
            'method' => 'put',
            'style' => $style,
            // The first request saved nothing, so the confirm resubmits the full
            // payload plus the flag and the chosen mode — the server re-validates
            // and re-runs everything from scratch.
            'data' => [
                'confirm_teachers_change' => true,
                'change_mode' => $mode,
                'payload' => $payload,
            ],
        ];

        if (self::sameImpact($correction, $fromNow)) {
            $messages = array_merge(
                ['Cette modification change ce que reçoivent les enseignants.'],
                self::impactLines($correction, $admin),
                [self::RESPONSIBILITY_LINE]
            );
            $details = $admin ? self::impactDetails($correction) : [];

            return new self(
                self::TONE_WARNING,
                'Modifier les enseignants ?',
                $messages,
                $details,
                [$action('Confirmer la modification', TeacherMembershipPaymentService::CHANGE_CORRECTION, 'danger')],
                $details === [] ? null : self::ADMIN_ONLY_NOTE,
            );
        }

        $messages = [
            'Pourquoi modifiez-vous cette adhésion ? Choisissez l\'un des deux boutons :',
            '« Corriger une erreur » : l\'adhésion était mal saisie. Toutes les factures sont recalculées : l\'ancien enseignant rend tout, le nouveau est payé pour tous les mois.',
            '« Changer à partir de ce mois » : un vrai changement. Les mois passés restent à l\'enseignant qui les a donnés ; seules les factures du mois en cours et à venir changent.',
        ];

        foreach (self::impactLines($correction, $admin) as $line) {
            $messages[] = 'Si correction : '.$line;
        }

        foreach (self::impactLines($fromNow, $admin) as $line) {
            $messages[] = 'Si changement à partir de ce mois : '.$line;
        }

        $messages[] = self::RESPONSIBILITY_LINE;

        $details = [];

        if ($admin) {
            foreach (self::impactDetails($correction) as $row) {
                $details[] = ['label' => 'Correction · '.$row['label']] + $row;
            }

            foreach (self::impactDetails($fromNow) as $row) {
                $details[] = ['label' => 'À partir de ce mois · '.$row['label']] + $row;
            }
        }

        return new self(
            self::TONE_WARNING,
            'Correction ou changement d\'enseignant ?',
            $messages,
            $details,
            [
                $action('Corriger une erreur', TeacherMembershipPaymentService::CHANGE_CORRECTION, 'danger'),
                $action('Changer à partir de ce mois', TeacherMembershipPaymentService::CHANGE_FROM_NOW, 'primary'),
            ],
            $details === [] ? null : self::ADMIN_ONLY_NOTE,
        );
    }

    /**
     * The lines every role reads. Names of teachers who lose money are shown to
     * everyone — the assistant must know whose wallet they touch; amounts only to
     * the admin.
     *
     * @return array<int, string>
     */
    private static function impactLines(array $impact, bool $admin): array
    {
        $losers = array_values(array_filter($impact['teachers'] ?? [], fn ($row) => $row['net'] < 0));
        $gainers = array_values(array_filter($impact['teachers'] ?? [], fn ($row) => $row['net'] > 0));

        if ($losers === [] && $gainers === []) {
            return ['Aucun portefeuille ne change.'];
        }

        $names = fn (array $rows) => implode(', ', array_map(fn ($row) => $row['teacher_name'] ?: 'Enseignant #'.$row['teacher_id'], $rows));
        $lines = [];

        if ($losers !== []) {
            $lines[] = $admin
                ? number_format((float) $impact['debited'], 2, ',', ' ').' DH seront retirés du portefeuille de : '.$names($losers).'.'
                : 'De l\'argent sera retiré du portefeuille de : '.$names($losers).'.';
        }

        if ($gainers !== []) {
            $lines[] = $admin
                ? number_format((float) $impact['credited'], 2, ',', ' ').' DH seront versés à : '.$names($gainers).'.'
                : 'De l\'argent sera versé à : '.$names($gainers).'.';
        }

        if (array_filter($losers, fn ($row) => ($row['wallet_after'] ?? 0) < 0) !== []) {
            $lines[] = 'Un portefeuille passera en négatif : la dette sera déduite des prochains gains de l\'enseignant.';
        }

        return $lines;
    }

    /**
     * Per-teacher rows. Admin only — this is payroll.
     *
     * @return array<int, array{label: string, value: string, note: string}>
     */
    private static function impactDetails(array $impact): array
    {
        return array_map(fn ($row) => [
            'label' => $row['teacher_name'] ?: 'Enseignant #'.$row['teacher_id'],
            'value' => ($row['net'] > 0 ? '+' : '').number_format((float) $row['net'], 2, ',', ' ').' DH',
            'note' => $row['wallet_after'] === null
                ? ''
                : 'Solde après : '.number_format((float) $row['wallet_after'], 2, ',', ' ').' DH'
                    .($row['wallet_after'] < 0 ? ' (dette)' : ''),
        ], $impact['teachers'] ?? []);
    }

    private static function sameImpact(array $a, array $b): bool
    {
        $key = fn (array $impact) => array_map(fn ($row) => [$row['teacher_id'], $row['net']], $impact['teachers'] ?? []);

        return $key($a) === $key($b);
    }

    private static function blockNote(string $reason): string
    {
        return match ($reason) {
            'wallet_insufficient' => 'Non repris : solde insuffisant',
            'record_inactive' => 'Versement déjà désactivé : à régulariser',
            'already_reversed' => 'Déjà repris (aucun mouvement)',
            default => 'Non repris',
        };
    }

    /**
     * Build the notice for an invoice that could not be processed.
     *
     * @param  array<int, string>  $errors
     */
    public static function fromProcessingErrors(array $errors): ?self
    {
        $errors = array_values(array_filter($errors));

        if ($errors === []) {
            return null;
        }

        return self::error(
            'La facture n\'a pas pu être enregistrée',
            $errors,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'tone' => $this->tone,
            'title' => $this->title,
            'messages' => array_values($this->messages),
            'details' => array_values($this->details),
            'actions' => array_values($this->actions),
            'admin_note' => $this->adminOnlyNote,
        ];
    }
}
