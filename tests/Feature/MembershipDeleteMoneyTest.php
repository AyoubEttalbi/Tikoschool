<?php

use App\Models\Invoice;
use App\Models\Membership;
use App\Models\Offer;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\TeacherMembershipPayment;
use App\Models\TeacherWalletEntry;
use App\Models\User;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Activity;

/*
 * SUITE — deleting a membership that holds teacher money.
 *
 * Dec 2026: there is no claw-back deadline any more, so there is no "settled"
 * money either. A membership with a paid invoice is ALWAYS blocked, however old
 * the payment: each paid invoice is deleted first, through its own confirmation
 * (which takes the teachers' share back), then the emptied membership deletes in
 * one click. (Until then, invoices older than 7 days took a "settled delete" path
 * that froze the rows and let the teachers keep the money.)
 */

function makePaidMembershipFixture(int $daysSincePayment = 10): array
{
    Carbon::setTestNow('2026-08-03 10:00:00');

    $school = App\Models\School::factory()->create();
    $admin = User::factory()->create(['role' => 'admin']);

    $teacher = Teacher::factory()->create(['wallet' => 0]);
    $teacher->schools()->attach($school->id);

    $student = Student::factory()->create(['schoolId' => $school->id]);
    $offer = Offer::factory()->create([
        'price' => 200.0,
        'subjects' => ['Math'],
        'percentage' => ['Math' => 50],
    ]);

    $membership = Membership::factory()->create([
        'student_id' => $student->id,
        'offer_id' => $offer->id,
        'payment_status' => 'paid',
        'is_active' => true,
        'teachers' => [['teacherId' => $teacher->id, 'subject' => 'Math']],
    ]);

    $invoice = Invoice::factory()->create([
        'membership_id' => $membership->id,
        'student_id' => $student->id,
        'offer_id' => $offer->id,
        'totalAmount' => 200.0,
        'amountPaid' => 200.0,
        'rest' => 0,
        'months' => 1,
        'selected_months' => [now()->format('Y-m')],
        'billDate' => now()->startOfMonth(),
        'endDate' => now()->addMonth(),
        'includePartialMonth' => false,
    ]);

    (new App\Services\TeacherMembershipPaymentService)->processInvoicePayment($invoice, [
        'totalAmount' => 200.0,
        'amountPaid' => 200.0,
        'rest' => 0.0,
        'includePartialMonth' => false,
        'partialMonthAmount' => 0.0,
    ]);

    expect((float) $teacher->fresh()->wallet)->toBe(100.0, 'Fixture is wrong — no commission was paid.');

    // Age the payment without moving any money.
    Invoice::whereKey($invoice->id)->update(['last_payment_date' => now()->subDays($daysSincePayment)]);

    return compact('school', 'admin', 'teacher', 'student', 'offer', 'membership', 'invoice');
}

function membershipMoneySnapshot(Teacher $teacher): array
{
    return [
        'wallet' => round((float) $teacher->fresh()->wallet, 2),
        'ledger_count' => TeacherWalletEntry::count(),
        'ledger_sum' => round((float) TeacherWalletEntry::sum('amount'), 2),
        'records' => TeacherMembershipPayment::orderBy('id')->get()->map(fn ($r) => [
            $r->id, $r->is_active, round((float) $r->total_paid_to_teacher, 2),
            round((float) $r->immediate_wallet_amount, 2), $r->months_rest_not_paid_yet,
        ])->all(),
    ];
}

afterEach(function () {
    Carbon::setTestNow();
});

test('a paid membership is blocked whatever the age of the payment', function (int $days) {
    $f = makePaidMembershipFixture($days);
    extract($f);

    $before = membershipMoneySnapshot($teacher);

    $this->actingAs($admin)->delete("/memberships/{$membership->id}")->assertRedirect();

    expect(session('payment_notice')['tone'] ?? null)->toBe('error', 'Paid money keeps the hard block.')
        ->and(implode(' ', session('payment_notice')['messages'] ?? []))->toContain('Supprimez chaque facture')
        ->and($membership->fresh()->trashed())->toBeFalse('Nothing deleted.')
        ->and(membershipMoneySnapshot($teacher))->toBe($before, 'No money moved, no ledger noise.');
})->with([2, 10, 365]);

test('deleting the paid invoice first, then the membership, takes the money back', function () {
    $f = makePaidMembershipFixture(60);
    extract($f);

    $this->actingAs($admin)->delete("/invoices/{$invoice->id}", ['confirm_wallet_debit' => true])->assertRedirect();

    expect((float) $teacher->fresh()->wallet)->toBe(0.0, 'Sixty days old, and still taken back.');

    $this->actingAs($admin)->delete("/memberships/{$membership->id}")->assertRedirect();

    expect($membership->fresh()->trashed())->toBeTrue('The emptied membership deletes in one click.')
        ->and(TeacherMembershipPayment::where('membership_id', $membership->id)->where('is_active', true)->count())->toBe(0)
        ->and(App\Support\LedgerShortfall::find())->toBeEmpty('No ledger-vs-record divergence.');
});

test('an old partial payment is blocked like any other', function () {
    $f = makePaidMembershipFixture(30);
    extract($f);

    Invoice::whereKey($invoice->id)->update(['amountPaid' => 120.0, 'rest' => 80.0]);

    $this->actingAs($admin)->delete("/memberships/{$membership->id}")->assertRedirect();

    expect($membership->fresh()->trashed())->toBeFalse()
        ->and(session('payment_notice')['tone'] ?? null)->toBe('error');
});

test('a stranded paid row on a trashed invoice stays blocked', function () {
    // A paid row survived its own invoice's deletion: needs manual review.
    $f = makePaidMembershipFixture(10);
    extract($f);

    $invoice->delete();

    $this->actingAs($admin)->delete("/memberships/{$membership->id}")->assertRedirect();

    expect(session('payment_notice')['tone'] ?? null)->toBe('error')
        ->and(implode(' ', session('payment_notice')['messages'] ?? []))->toContain('manuellement')
        ->and($membership->fresh()->trashed())->toBeFalse('Nothing deleted.');
});

test('a paid row on an edited-down zero invoice stays blocked', function () {
    // Invoice edited down to zero after payment, record still holding money:
    // the two signals diverge, so this needs manual review, never a silent go.
    $f = makePaidMembershipFixture(10);
    extract($f);

    Invoice::whereKey($invoice->id)->update(['amountPaid' => 0.0, 'rest' => 200.0]);

    $this->actingAs($admin)->delete("/memberships/{$membership->id}")->assertRedirect();

    expect(session('payment_notice')['tone'] ?? null)->toBe('error')
        ->and($membership->fresh()->trashed())->toBeFalse('Nothing deleted.')
        ->and((float) $teacher->fresh()->wallet)->toBe(100.0, 'No money moved.');
});

test('deleting a membership twice logs it once', function () {
    $f = makePaidMembershipFixture(10);
    extract($f);

    $this->actingAs($admin)->delete("/invoices/{$invoice->id}", ['confirm_wallet_debit' => true])->assertRedirect();
    $this->actingAs($admin)->delete("/memberships/{$membership->id}")->assertRedirect();
    expect($membership->fresh()->trashed())->toBeTrue();

    $this->actingAs($admin)->delete("/memberships/{$membership->id}")->assertRedirect();

    expect(Activity::where('subject_type', Membership::class)->where('subject_id', $membership->id)->count())
        ->toBe(1, 'One delete, one log line.');
});

test('invoice store ignores a client-supplied backdated payment clock', function () {
    // H1: last_payment_date is the cashier's payment clock, so the store must
    // stamp it server-side — a crafted POST must not rewrite payment history.
    // (It used to also drive the 7-day claw-back deadline, removed Dec 2026.)
    Carbon::setTestNow('2026-08-03 10:00:00');

    $school = App\Models\School::factory()->create();
    $admin = User::factory()->create(['role' => 'admin']);
    $teacher = Teacher::factory()->create(['wallet' => 0]);
    $teacher->schools()->attach($school->id);
    $student = Student::factory()->create(['schoolId' => $school->id]);
    $offer = Offer::factory()->create([
        'price' => 200.0,
        'subjects' => ['Math'],
        'percentage' => ['Math' => 50],
    ]);
    $membership = Membership::factory()->create([
        'student_id' => $student->id,
        'offer_id' => $offer->id,
        'teachers' => [['teacherId' => $teacher->id, 'subject' => 'Math']],
    ]);

    $this->actingAs($admin)->post('/invoices', [
        'membership_id' => $membership->id,
        'student_id' => $student->id,
        'months' => 1,
        'selected_months' => ['2026-08'],
        'billDate' => '2026-08-01',
        'creationDate' => '2026-08-03',
        'totalAmount' => 200.0,
        'amountPaid' => 200.0,
        'rest' => 0,
        'includePartialMonth' => false,
        // The attack: claim the money moved a month ago.
        'last_payment_date' => '2026-07-01 10:00:00',
    ]);

    $invoice = Invoice::latest('id')->first();

    expect($invoice)->not->toBeNull()
        ->and($invoice->last_payment_date)->not->toBeNull('A paid invoice stamps the clock.')
        ->and(Carbon::parse($invoice->last_payment_date)->format('Y-m-d'))->toBe('2026-08-03', 'Server time wins, not the posted backdate.');
});
