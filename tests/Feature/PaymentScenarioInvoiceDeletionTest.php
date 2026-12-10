<?php

use App\Models\Level;
use App\Models\TeacherWalletEntry;
use App\Services\TeacherMembershipPaymentService;
use Illuminate\Support\Carbon;
use Tests\Support\PaymentScenario;

/*
 * SCENARIO SUITE 3 — deleting an invoice.
 *
 * THE RULE (Dec 2026 — the 7-day claw-back deadline was removed)
 * --------
 * Deleting an invoice takes back every dirham credited to its teachers, however long
 * ago it was paid, and cancels the scheduled months that were never paid so the cron
 * cannot pay them later. Money the teacher already received in cash is taken anyway,
 * as a debt (negative wallet) that the next commissions absorb.
 *
 * The caller gets back a structured outcome naming each teacher and the amount, so the
 * confirmation dialog and the log can say exactly what happened.
 */

beforeEach(function () {
    Carbon::setTestNow('2026-08-10 09:00:00');
    Level::factory()->create();
});

afterEach(function () {
    Carbon::setTestNow();
});

// ------------------------------------------------------------------------- the claw-back

test('deleting the same day takes the money back', function () {
    $s = PaymentScenario::make(['Math' => 50]);
    $s->bill(months: ['2026-08'], total: 1000, paid: 1000, billDate: '2026-08-10');

    expect($s->wallet('Math'))->toBe(500.0);

    $outcome = $s->deleteInvoice();

    expect($s->wallet('Math'))->toBe(0.0)
        ->and($outcome['reversed'])->toBeTrue()
        ->and($outcome['total_reversed'])->toBe(500.0)
        ->and($outcome['debt'])->toBe(0.0);
});

test('deleting long after the payment still takes all the money back', function (int $days) {
    $s = PaymentScenario::make(['Math' => 50]);
    $s->bill(months: ['2026-08'], total: 1000, paid: 1000, billDate: '2026-08-01');

    Carbon::setTestNow(now()->copy()->addDays($days)->setTime(9, 0));

    $outcome = $s->deleteInvoice();

    expect($s->wallet('Math'))->toBe(0.0, "Day {$days}: there is no deadline any more.")
        ->and($outcome['reversed'])->toBeTrue()
        ->and($outcome['total_reversed'])->toBe(500.0)
        ->and($outcome['blocked'])->toBe([]);
})->with([7, 8, 30, 365]);

test('a half-paid invoice only claws back the half that was actually credited', function () {
    $s = PaymentScenario::make(['Math' => 50]);
    $s->bill(months: ['2026-08'], total: 1000, paid: 400, billDate: '2026-08-10');

    expect($s->wallet('Math'))->toBe(200.0);

    $outcome = $s->deleteInvoice();

    expect($s->wallet('Math'))->toBe(0.0)
        ->and($outcome['total_reversed'])->toBe(200.0);
});

test('deleting an unpaid invoice reverses nothing and says so plainly', function () {
    $s = PaymentScenario::make(['Math' => 50]);
    $s->bill(months: ['2026-08'], total: 1000, paid: 0, billDate: '2026-08-10');

    $outcome = $s->deleteInvoice();

    expect($s->wallet('Math'))->toBe(0.0)
        ->and($outcome['total_reversed'])->toBe(0.0)
        ->and($outcome['reversed'])->toBeFalse();
});

test('an invoice billed in advance is cancelled before its month ever pays', function () {
    // Paid in August for September: nothing has been credited yet, so nothing comes
    // back — but the queued September must never be paid by the cron afterwards.
    $s = PaymentScenario::make(['Math' => 50]);
    $s->bill(months: ['2026-09'], total: 1000, paid: 1000, billDate: '2026-09-20');

    $s->deleteInvoice();
    (new TeacherMembershipPaymentService)->processMonthlyPayments('2026-09');

    expect($s->wallet('Math'))->toBe(0.0);
});

// ------------------------------------------------------------------------- multi-month

test('a multi-month invoice deleted early claws back every month already credited', function () {
    $s = PaymentScenario::make(['Math' => 30]);
    $s->bill(months: ['2026-08', '2026-09', '2026-10'], total: 3000, paid: 3000, billDate: '2026-08-10');

    expect($s->wallet('Math'))->toBe(300.0, 'Only August has been credited so far.');

    $outcome = $s->deleteInvoice();

    expect($s->wallet('Math'))->toBe(0.0)
        ->and($outcome['total_reversed'])->toBe(300.0);
});

test('a multi-month invoice deleted early after the cron has run claws back all of it', function () {
    $s = PaymentScenario::make(['Math' => 30]);
    $s->bill(months: ['2026-08', '2026-09', '2026-10'], total: 3000, paid: 3000, billDate: '2026-09-01');

    // September and October both run, then the clerk deletes. Three weeks have passed
    // since the original payment, so the window only still be open because money moved
    // again: the pupil tops up on the 1st (exactly what InvoiceController::update()
    // stamps), and the clerk deletes the invoice the same day.
    $s->advanceToMonth('2026-09', dayOfMonth: 1);
    expect($s->wallet('Math'))->toBeGreaterThan(0.0);

    $s->invoice->update(['last_payment_date' => now()]);

    $walletBefore = $s->wallet('Math');
    $outcome = $s->deleteInvoice();

    expect($s->wallet('Math'))->toBe(0.0, 'Everything credited for this invoice comes back.')
        ->and($outcome['total_reversed'])->toBe($walletBefore);
});

test('a multi-month invoice deleted weeks later takes back the paid months and cancels the rest', function () {
    $s = PaymentScenario::make(['Math' => 30]);
    $s->bill(months: ['2026-08', '2026-09', '2026-10'], total: 3000, paid: 3000, billDate: '2026-08-01');

    expect($s->wallet('Math'))->toBe(300.0);

    Carbon::setTestNow(now()->copy()->addDays(20)->setTime(9, 0));
    $outcome = $s->deleteInvoice();

    expect($s->wallet('Math'))->toBe(0.0, 'August comes back too: there is no deadline.')
        ->and($outcome['total_reversed'])->toBe(300.0);

    // The crucial half: the cancelled months must never be paid afterwards.
    (new TeacherMembershipPaymentService)->processMonthlyPayments('2026-09');
    (new TeacherMembershipPaymentService)->processMonthlyPayments('2026-10');

    expect($s->wallet('Math'))->toBe(0.0, 'A deleted invoice must not keep paying out month after month.');
});

// ------------------------------------------------------------------------ safety rails

test('deleting the same invoice twice never debits twice', function () {
    $s = PaymentScenario::make(['Math' => 50]);
    $s->bill(months: ['2026-08'], total: 1000, paid: 1000, billDate: '2026-08-10');

    $service = new TeacherMembershipPaymentService;
    $service->reverseInvoicePayments($s->invoice);
    $service->reverseInvoicePayments($s->invoice);

    expect($s->wallet('Math'))->toBe(0.0)
        ->and($s->ledgerTotal('Math'))->toBe(0.0, 'A second reversal must not push the ledger negative.');
});

test('a reversal on a wallet already paid out in cash records a debt', function () {
    $s = PaymentScenario::make(['Math' => 50]);
    $s->bill(months: ['2026-08'], total: 1000, paid: 1000, billDate: '2026-08-10');

    // The teacher is paid out in cash before the invoice is deleted.
    (new App\Services\TeacherWalletService)->debit(
        $s->teachers['Math'],
        500,
        TeacherWalletEntry::REASON_ADJUSTMENT,
        null,
        null,
        null,
        'monthly payout to teacher'
    );
    expect($s->wallet('Math'))->toBe(0.0);

    $outcome = $s->deleteInvoice();

    // Dec 2026 (client decision): the money is taken anyway, as a debt the teacher's
    // next commissions absorb. It used to clamp at zero and leave the 500 behind.
    expect($s->wallet('Math'))->toBe(-500.0)
        ->and($outcome['debt'])->toBe(500.0)
        ->and($outcome['blocked'])->toBe([])
        ->and($s->ledgerTotal('Math'))->toBe(-500.0, 'The ledger agrees with the wallet.');
});

test('the debt is absorbed by the next commission', function () {
    $s = PaymentScenario::make(['Math' => 50]);
    $s->bill(months: ['2026-08'], total: 1000, paid: 1000, billDate: '2026-08-10');

    (new App\Services\TeacherWalletService)->debit($s->teachers['Math'], 500, TeacherWalletEntry::REASON_ADJUSTMENT, null, null, null, 'cash payout');
    $s->deleteInvoice();
    expect($s->wallet('Math'))->toBe(-500.0);

    // The student is billed again (another month): the new commission pays the debt first.
    $s->bill(months: ['2026-08'], total: 1000, paid: 1000, billDate: '2026-08-10');

    expect($s->wallet('Math'))->toBe(0.0);
});

test('both subjects are reversed when one teacher teaches two on the same membership', function () {
    $s = PaymentScenario::make(['Math' => 30, 'Physique' => 30]);
    // Point the second subject at the SAME teacher — legitimate, and it used to collide.
    $s->membership->update(['teachers' => [
        ['teacherId' => $s->teachers['Math']->id, 'subject' => 'Math'],
        ['teacherId' => $s->teachers['Math']->id, 'subject' => 'Physique'],
    ]]);
    $s->teachers['Physique'] = $s->teachers['Math'];

    $s->bill(months: ['2026-08'], total: 1000, paid: 1000, billDate: '2026-08-10');
    expect($s->wallet('Math'))->toBe(600.0, '30% + 30% of 1000, both to the same teacher.');

    $outcome = $s->deleteInvoice();

    expect($s->wallet('Math'))->toBe(0.0)
        ->and($outcome['total_reversed'])->toBe(600.0, 'Both subject records must be reversed, not just the first.');
});

test('the outcome names every affected teacher so the UI can list them', function () {
    $s = PaymentScenario::make(['Math' => 40, 'Physique' => 20]);
    $s->bill(months: ['2026-08'], total: 1000, paid: 1000, billDate: '2026-08-01');

    Carbon::setTestNow(now()->copy()->addDays(40)->setTime(9, 0));
    $outcome = $s->deleteInvoice();

    expect($outcome['applied'])->toHaveCount(2)
        ->and(array_sum(array_column($outcome['applied'], 'amount')))->toBe(600.0)
        ->and(array_column($outcome['applied'], 'subject'))->toEqualCanonicalizing(['Math', 'Physique'])
        ->and(array_column($outcome['applied'], 'teacher_name'))->each->not->toBeEmpty();
});
