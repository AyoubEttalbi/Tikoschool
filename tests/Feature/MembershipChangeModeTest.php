<?php

use App\Models\Invoice;
use App\Models\Membership;
use App\Models\Offer;
use App\Models\Teacher;
use App\Models\TeacherMembershipPayment;
use App\Models\TeacherWalletEntry;
use App\Models\User;
use App\Services\TeacherMembershipPaymentService;
use App\Services\TeacherWalletService;
use App\Support\PaymentNotice;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Activity;

/*
 * SUITE — "correction" or "change from this month" (Dec 2026).
 *
 * Changing a membership's teacher is one of two things, and only the person saving
 * knows which:
 *
 *   CORRECTION   the wrong teacher was entered. Every invoice is redone: the wrong
 *                teacher gives everything back (as a debt if already paid out), the
 *                right one is paid for every month.
 *
 *   FROM_NOW     a real change. Finished invoices stay with the teacher who taught
 *                them; only the running ones move.
 *
 * The dialog simulates both, states what each will do, and lets the user pick.
 * Fixture: monthly invoices for September and October (both paid, 20% PC share =
 * 60 DH a month), today is October 20 — September is finished, October is running.
 */

afterEach(fn () => Carbon::setTestNow());

function changeModeFixture(): array
{
    Carbon::setTestNow('2026-09-03 10:00:00');

    $school = App\Models\School::factory()->create();
    $admin = User::factory()->create(['role' => 'admin']);
    $math = Teacher::factory()->create(['wallet' => 0, 'last_name' => 'Mathlast']);
    $wrong = Teacher::factory()->create(['wallet' => 0, 'last_name' => 'Wronglast']);
    $right = Teacher::factory()->create(['wallet' => 0, 'last_name' => 'Rightlast']);

    foreach ([$math, $wrong, $right] as $t) {
        $t->schools()->attach($school->id);
    }

    $student = App\Models\Student::factory()->create(['schoolId' => $school->id]);
    $offer = Offer::factory()->create(['price' => 300.0, 'subjects' => ['Math', 'PC'], 'percentage' => ['Math' => 20, 'PC' => 20]]);
    $membership = Membership::factory()->create([
        'student_id' => $student->id, 'offer_id' => $offer->id, 'payment_status' => 'paid', 'is_active' => true,
        'teachers' => [['teacherId' => $math->id, 'subject' => 'Math'], ['teacherId' => $wrong->id, 'subject' => 'PC']],
    ]);

    $invoices = [];

    foreach (['2026-09', '2026-10'] as $month) {
        Carbon::setTestNow("{$month}-03 10:00:00");

        $invoice = Invoice::factory()->create([
            'membership_id' => $membership->id, 'student_id' => $student->id, 'offer_id' => $offer->id,
            'totalAmount' => 300.0, 'amountPaid' => 300.0, 'rest' => 0, 'months' => 1,
            'selected_months' => [$month], 'billDate' => "{$month}-01", 'endDate' => Carbon::parse("{$month}-01")->endOfMonth(),
            'includePartialMonth' => false, 'last_payment_date' => now(),
        ]);

        (new TeacherMembershipPaymentService)->processInvoicePayment($invoice, [
            'totalAmount' => 300.0, 'amountPaid' => 300.0, 'rest' => 0, 'includePartialMonth' => false, 'partialMonthAmount' => 0.0,
        ]);

        $invoices[$month] = $invoice;
    }

    Carbon::setTestNow('2026-10-20 10:00:00');

    expect(round((float) $wrong->fresh()->wallet, 2))->toBe(120.0, 'Fixture: PC paid for September and October.');

    return compact('school', 'admin', 'math', 'wrong', 'right', 'student', 'offer', 'membership', 'invoices');
}

function changeModePayload(array $f): array
{
    return [
        'student_id' => $f['student']->id,
        'offer_id' => $f['offer']->id,
        'teachers' => [
            ['teacherId' => $f['math']->id, 'subject' => 'Math', 'amount' => 60],
            ['teacherId' => $f['right']->id, 'subject' => 'PC', 'amount' => 60],
        ],
    ];
}

function cmWallet(Teacher $t): float
{
    return round((float) $t->fresh()->wallet, 2);
}

function changeModeAssistant(array $f): User
{
    $email = 'assistant-mode@example.com';
    $user = User::factory()->create(['role' => 'assistant', 'email' => $email]);
    App\Models\Assistant::factory()->create(['email' => $email])->schools()->attach($f['school']->id);

    return $user;
}

test('swapping a teacher with finished invoices asks which kind of change it is', function () {
    $f = changeModeFixture();
    $ledgerBefore = TeacherWalletEntry::count();

    $this->actingAs($f['admin'])->put("/memberships/{$f['membership']->id}", changeModePayload($f))->assertRedirect();

    $notice = session('payment_notice');
    $modes = array_map(fn ($a) => $a['data']['change_mode'], $notice['actions']);

    expect($notice['actions'])->toHaveCount(2)
        ->and($modes)->toBe([TeacherMembershipPaymentService::CHANGE_CORRECTION, TeacherMembershipPaymentService::CHANGE_FROM_NOW])
        ->and($notice['actions'][0]['label'])->toBe('Corriger une erreur')
        ->and($notice['actions'][1]['label'])->toBe('Changer à partir de ce mois')
        // Both outcomes were simulated, and both rolled back.
        ->and(TeacherWalletEntry::count())->toBe($ledgerBefore)
        ->and(cmWallet($f['wrong']))->toBe(120.0)
        ->and($f['membership']->fresh()->teachers[1]['teacherId'])->toBe((int) $f['wrong']->id, 'Nothing saved.');

    // The admin reads each option's real figures: correction takes 120, from-now 60.
    $text = implode(' ', $notice['messages']);
    expect($text)->toContain('Si correction : 120,00 DH')
        ->and($text)->toContain('Si changement à partir de ce mois : 60,00 DH');
});

test('a correction moves every month to the right teacher', function () {
    $f = changeModeFixture();

    $this->actingAs($f['admin'])->put("/memberships/{$f['membership']->id}", [
        'confirm_teachers_change' => true,
        'change_mode' => TeacherMembershipPaymentService::CHANGE_CORRECTION,
        'payload' => changeModePayload($f),
    ])->assertRedirect();

    expect(cmWallet($f['wrong']))->toBe(0.0, 'The wrong teacher gives back September AND October.')
        ->and(cmWallet($f['right']))->toBe(120.0, 'The right teacher is paid for both months.')
        ->and(cmWallet($f['math']))->toBe(120.0, 'The kept teacher nets to zero.');
});

test('a change from this month leaves the finished month with the teacher who taught it', function () {
    $f = changeModeFixture();

    $this->actingAs($f['admin'])->put("/memberships/{$f['membership']->id}", [
        'confirm_teachers_change' => true,
        'change_mode' => TeacherMembershipPaymentService::CHANGE_FROM_NOW,
        'payload' => changeModePayload($f),
    ])->assertRedirect();

    $septemberRecord = TeacherMembershipPayment::where('invoice_id', $f['invoices']['2026-09']->id)
        ->where('teacher_id', $f['wrong']->id)->first();

    expect(cmWallet($f['wrong']))->toBe(60.0, 'September stays with the teacher who taught it.')
        ->and(cmWallet($f['right']))->toBe(60.0, 'October moves to the new teacher.')
        ->and(cmWallet($f['math']))->toBe(120.0)
        ->and($septemberRecord->is_active)->toBeTrue('The finished invoice is left exactly as it was.')
        ->and(TeacherMembershipPayment::where('invoice_id', $f['invoices']['2026-09']->id)
            ->where('teacher_id', $f['right']->id)->exists())->toBeFalse('Nobody new is paid for September.');
});

test('a correction on a teacher already paid out in cash records a debt', function () {
    $f = changeModeFixture();
    (new TeacherWalletService)->debit($f['wrong'], 120, TeacherWalletEntry::REASON_PAYOUT, null, null, null, 'cash payout');

    $this->actingAs($f['admin'])->put("/memberships/{$f['membership']->id}", changeModePayload($f));
    expect(implode(' ', session('payment_notice')['messages']))->toContain('négatif'); // the debt is announced before it happens

    $this->actingAs($f['admin'])->put("/memberships/{$f['membership']->id}", [
        'confirm_teachers_change' => true,
        'change_mode' => TeacherMembershipPaymentService::CHANGE_CORRECTION,
        'payload' => changeModePayload($f),
    ])->assertRedirect();

    expect(cmWallet($f['wrong']))->toBe(-120.0, 'Recorded as a debt the next commissions absorb.')
        ->and(cmWallet($f['right']))->toBe(120.0);
});

test('a confirm without a valid mode asks again instead of guessing', function () {
    $f = changeModeFixture();

    $this->actingAs($f['admin'])->put("/memberships/{$f['membership']->id}", [
        'confirm_teachers_change' => true,
        'change_mode' => 'whatever',
        'payload' => changeModePayload($f),
    ])->assertRedirect();

    expect(session('payment_notice')['actions'])->toHaveCount(2)
        ->and(cmWallet($f['wrong']))->toBe(120.0, 'Nothing moved.')
        ->and($f['membership']->fresh()->teachers[1]['teacherId'])->toBe((int) $f['wrong']->id);
});

test('the assistant sees which teachers are affected but no amount', function () {
    $f = changeModeFixture();

    $this->actingAs(changeModeAssistant($f))->put("/memberships/{$f['membership']->id}", changeModePayload($f))->assertRedirect();

    $notice = session('payment_notice');
    $text = implode(' ', $notice['messages']);

    expect($notice['details'])->toBe([])
        ->and($text)->toContain('Wronglast')
        ->and($text)->toContain('Rightlast')
        ->and($text)->toContain(PaymentNotice::RESPONSIBILITY_LINE)
        ->and($text)->not->toContain('DH')
        ->and($text)->not->toContain('120')
        ->and($text)->not->toContain('60');
});

test('the confirmed change is logged with the mode and who confirmed it', function () {
    $f = changeModeFixture();
    $assistant = changeModeAssistant($f);

    $this->actingAs($assistant)->put("/memberships/{$f['membership']->id}", [
        'confirm_teachers_change' => true,
        'change_mode' => TeacherMembershipPaymentService::CHANGE_CORRECTION,
        'payload' => changeModePayload($f),
    ])->assertRedirect();

    $log = Activity::where('description', 'like', 'Retrait portefeuille confirmé%')
        ->where('subject_type', Membership::class)->latest('id')->first();

    expect($log)->not->toBeNull()
        ->and($log->causer_id)->toBe($assistant->id)
        ->and($log->properties['mode'])->toBe(TeacherMembershipPaymentService::CHANGE_CORRECTION)
        ->and($log->properties['confirmed_by_role'])->toBe('assistant')
        ->and((float) $log->properties['debited'])->toBe(120.0);
});

test('editing a finished invoice after a from-now change settles the teacher who taught it', function () {
    // Found while removing the deadline: after a from-now change, the September
    // invoice is still held by the old teacher. Correcting that invoice later used
    // to process the membership's CURRENT teachers — paying the new teacher for
    // September on top of the old one (the subject paid twice, prod 7502 class).
    $f = changeModeFixture();

    $this->actingAs($f['admin'])->put("/memberships/{$f['membership']->id}", [
        'confirm_teachers_change' => true,
        'change_mode' => TeacherMembershipPaymentService::CHANGE_FROM_NOW,
        'payload' => changeModePayload($f),
    ])->assertRedirect();

    // The student is refunded half of September.
    $september = $f['invoices']['2026-09'];
    $this->actingAs($f['admin'])->put("/invoices/{$september->id}", [
        'membership_id' => $f['membership']->id,
        'student_id' => $f['student']->id,
        'months' => 1,
        'selected_months' => ['2026-09'],
        'billDate' => '2026-09-01',
        'totalAmount' => 300,
        'amountPaid' => 150,
        'rest' => 150,
        'includePartialMonth' => false,
        'confirm_wallet_debit' => true,
    ])->assertSessionHasNoErrors();

    expect(cmWallet($f['wrong']))->toBe(30.0, 'The September teacher keeps the share of what was paid: 60 → 30.')
        ->and(cmWallet($f['right']))->toBe(60.0, 'The new teacher still holds only October.')
        ->and(TeacherMembershipPayment::where('invoice_id', $september->id)
            ->where('teacher_id', $f['right']->id)->exists())->toBeFalse('Never paid for a month they did not teach.');
});

test('a membership whose only invoice is running gets one button, no question', function () {
    $f = changeModeFixture();
    $f['invoices']['2026-09']->forceDelete();
    TeacherMembershipPayment::where('invoice_id', $f['invoices']['2026-09']->id)->delete();
    TeacherWalletEntry::where('invoice_id', $f['invoices']['2026-09']->id)->delete();

    $this->actingAs($f['admin'])->put("/memberships/{$f['membership']->id}", changeModePayload($f))->assertRedirect();

    expect(session('payment_notice')['actions'])->toHaveCount(1)
        ->and(session('payment_notice')['actions'][0]['label'])->toBe('Confirmer la modification');
});
