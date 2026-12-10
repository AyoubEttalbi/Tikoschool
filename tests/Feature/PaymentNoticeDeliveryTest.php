<?php

use App\Models\Level;
use App\Models\User;
use App\Support\PaymentNotice;
use Illuminate\Support\Carbon;
use Tests\Support\PaymentScenario;

/*
 * SCENARIO SUITE 5 — does the warning actually reach the screen?
 *
 * Suites 1-4 prove the money is right and that the service explains itself. That is worth
 * nothing if the explanation stops at the controller. These tests follow one notice the
 * whole way:
 *
 *     service outcome -> PaymentNotice -> session('payment_notice') -> Inertia flash.payment
 *
 * The last hop is the one that silently broke before: several pages read `flash.success`
 * while the middleware only ever shared `flash.message`, so those banners never rendered
 * and nobody noticed, because a banner that never appears looks exactly like a banner with
 * nothing to say.
 */

beforeEach(function () {
    Carbon::setTestNow('2026-08-10 09:00:00');
    Level::factory()->create();
});

afterEach(function () {
    Carbon::setTestNow();
});

function admin(): User
{
    return User::factory()->create(['role' => 'admin']);
}

/*
 * Deleting a paid invoice asks first — at ANY age (Dec 2026: the 7-day claw-back
 * deadline is gone, so every delete takes the teachers' share back).
 *
 * The first request runs the delete inside a transaction, measures the wallets and
 * rolls back: nothing is written. The dialog states exactly what confirming will do;
 * only the confirmed request commits.
 */

/**
 * An assistant who is genuinely allowed to touch this student.
 *
 * SchoolScope authorizes by school membership, so an assistant with no school link is
 * refused before any of this is reached — and the test would pass for the wrong reason,
 * proving only that the request 403s rather than that the notice is redacted.
 */
function assistantAtStudentSchool(PaymentScenario $s): User
{
    $email = 'assistante@example.com';
    $user = User::factory()->create(['role' => 'assistant', 'email' => $email, 'name' => 'Assistante Test']);
    $assistant = App\Models\Assistant::factory()->create(['email' => $email]);
    $assistant->schools()->attach($s->student->schoolId);

    return $user;
}

function paidInvoiceScenario(int $daysLater = 10): PaymentScenario
{
    $s = PaymentScenario::make(['Math' => 50]);
    $s->bill(months: ['2026-08'], total: 1000, paid: 1000, billDate: '2026-08-01');

    Carbon::setTestNow(now()->copy()->addDays($daysLater)->setTime(9, 0));

    return $s;
}

/** The PUT the invoice form sends, for the scenario's invoice. */
function invoiceEditPayload(PaymentScenario $s, float $paid): array
{
    return [
        'membership_id' => $s->membership->id,
        'student_id' => $s->student->id,
        'months' => 1,
        'selected_months' => ['2026-08'],
        'billDate' => $s->invoice->billDate->format('Y-m-d'),
        'totalAmount' => 1000,
        'amountPaid' => $paid,
        'rest' => 1000 - $paid,
        'includePartialMonth' => false,
    ];
}

test('the first delete of a paid invoice asks and writes nothing', function () {
    $s = paidInvoiceScenario();
    $ledgerBefore = App\Models\TeacherWalletEntry::count();

    $this->actingAs(admin())->from('/students')->delete("/invoices/{$s->invoice->id}")->assertRedirect('/students');

    expect(App\Models\Invoice::find($s->invoice->id))->not->toBeNull('Still there until confirmed.')
        ->and($s->wallet('Math'))->toBe(500.0)
        ->and(App\Models\TeacherWalletEntry::count())->toBe($ledgerBefore, 'Not even a rolled-back ledger row survives.')
        ->and($s->record('Math')->is_active)->toBeTrue('A question must not deactivate the payout record.')
        ->and(session('payment_notice')['title'])->toBe('Supprimer cette facture ?')
        ->and(session('payment_notice')['tone'])->toBe('warning');
});

test('the dialog button resubmits the delete with the confirm flag', function () {
    $s = paidInvoiceScenario();

    $this->actingAs(admin())->from('/students')->delete("/invoices/{$s->invoice->id}");

    $action = session('payment_notice')['actions'][0];

    expect($action['method'])->toBe('delete')
        ->and($action['url'])->toBe("/invoices/{$s->invoice->id}")
        ->and($action['data'])->toBe(['confirm_wallet_debit' => true])
        ->and($action['label'])->toContain('Supprimer');
});

test('confirming deletes the invoice and takes the money back, however old the payment', function (int $days) {
    $s = paidInvoiceScenario($days);

    $this->actingAs(admin())->from('/students')
        ->delete("/invoices/{$s->invoice->id}", ['confirm_wallet_debit' => true])
        ->assertSessionHas('payment_notice', fn ($notice) => $notice['tone'] === 'success');

    expect(App\Models\Invoice::find($s->invoice->id))->toBeNull()
        ->and($s->wallet('Math'))->toBe(0.0);
})->with([0, 8, 45, 200]);

test('a confirmed delete is logged with who confirmed it and what it took', function () {
    $s = paidInvoiceScenario();
    $assistant = assistantAtStudentSchool($s);

    $this->actingAs($assistant)->from('/students')
        ->delete("/invoices/{$s->invoice->id}", ['confirm_wallet_debit' => true]);

    $log = Spatie\Activitylog\Models\Activity::where('description', 'like', 'Retrait portefeuille confirmé%')->latest('id')->first();

    expect($log)->not->toBeNull('Every confirmed debit leaves a trace.')
        ->and($log->causer_id)->toBe($assistant->id)
        ->and($log->properties['action'])->toBe('invoice.delete')
        ->and($log->properties['confirmed_by_role'])->toBe('assistant')
        ->and((float) $log->properties['debited'])->toBe(500.0)
        ->and($log->properties['teachers'][0]['teacher_id'])->toBe($s->teachers['Math']->id);
});

test('deleting an invoice nobody was paid for opens no dialog at all', function () {
    // A dialog after every routine delete is a dialog people dismiss without reading.
    $s = PaymentScenario::make(['Math' => 50]);
    $s->bill(months: ['2026-08'], total: 1000, paid: 0, billDate: '2026-08-10');

    $this->actingAs(admin())
        ->from('/students')
        ->delete("/invoices/{$s->invoice->id}")
        ->assertSessionMissing('payment_notice');

    expect(App\Models\Invoice::find($s->invoice->id))->toBeNull('Nothing to take back: deleted straight away.');
});

test('the question is shared to the front end as flash.payment', function () {
    // The hop that has broken before. Asserting the session alone would not catch it.
    $s = paidInvoiceScenario();
    $user = admin();

    $this->actingAs($user)->from('/students')->delete("/invoices/{$s->invoice->id}");

    $this->actingAs($user)
        ->get('/students')
        ->assertInertia(fn ($page) => $page
            ->where('flash.payment.tone', 'warning')
            ->has('flash.payment.messages')
            ->has('flash.payment.details', 1)
            ->has('flash.payment.actions', 1)
        );
});

test('every message the dialog will show is a complete French sentence', function () {
    // The dialog renders these verbatim. A raw array key or an English fragment leaking in
    // is not a cosmetic issue — it is the whole message the user gets.
    $s = PaymentScenario::make(['Math' => 40, 'Physique' => 30]);
    $s->bill(months: ['2026-08'], total: 1000, paid: 1000, billDate: '2026-08-01');

    $this->actingAs(admin())->from('/students')->delete("/invoices/{$s->invoice->id}");

    $messages = session('payment_notice')['messages'];

    expect($messages)->not->toBeEmpty();

    foreach ($messages as $message) {
        expect($message)->toEndWith('.')
            ->and($message)->not->toMatch('/\b(deadline_passed|wallet_empty|teacher_id|Array)\b/');
    }
});

/*
 * Per-teacher amounts are payroll.
 *
 * The assistant must know WHOSE wallet a confirmation touches — they are the one
 * responsible for pressing it — but never HOW MUCH anyone earns.
 */

test('an assistant sees whose wallet is debited but never an amount', function () {
    $s = paidInvoiceScenario();
    $assistant = assistantAtStudentSchool($s);

    $this->actingAs($assistant)->from('/students')->delete("/invoices/{$s->invoice->id}");

    $notice = session('payment_notice');
    $text = implode(' ', $notice['messages']);

    expect($notice['details'])->toBe([], 'The per-teacher table is admin-only.')
        ->and($notice['admin_note'])->toBeNull()
        ->and($text)->toContain($s->teachers['Math']->last_name) // whose wallet is touched
        ->and($text)->toContain('portefeuille')
        ->and($text)->toContain(PaymentNotice::RESPONSIBILITY_LINE)
        ->and($text)->not->toContain('500') // no amounts in the prose
        ->and($text)->not->toContain('DH');
});

test('an admin sees the amount per teacher and the balance it leaves', function () {
    $s = paidInvoiceScenario();

    $this->actingAs(admin())->from('/students')->delete("/invoices/{$s->invoice->id}");

    $notice = session('payment_notice');

    expect($notice['details'])->toHaveCount(1)
        ->and($notice['details'][0]['label'])->toContain($s->teachers['Math']->last_name)
        ->and($notice['details'][0]['value'])->toContain('-500')
        ->and($notice['details'][0]['note'])->toContain('Solde après')
        ->and(implode(' ', $notice['messages']))->toContain('500,00 DH')
        // The note is addressed to the admin: these figures are theirs alone.
        ->and($notice['admin_note'])->toBe('Ce détail n\'est visible que par vous.');
});

test('a debt is announced before it is created', function () {
    $s = paidInvoiceScenario();

    // The teacher was paid out in cash: the wallet no longer holds the 500.
    (new App\Services\TeacherWalletService)->debit($s->teachers['Math'], 500, App\Models\TeacherWalletEntry::REASON_PAYOUT, null, null, null, 'cash payout');

    $this->actingAs(admin())->from('/students')->delete("/invoices/{$s->invoice->id}");

    $notice = session('payment_notice');

    expect(implode(' ', $notice['messages']))->toContain('négatif')
        ->and($notice['details'][0]['note'])->toContain('(dette)')
        ->and($s->wallet('Math'))->toBe(0.0, 'Asking moved nothing.');
});

/*
 * Lowering an invoice asks too: the difference comes out of the teachers' wallets.
 */

test('lowering the amount paid asks first and writes nothing', function () {
    $s = paidInvoiceScenario();

    $this->actingAs(admin())->from('/students')
        ->put("/invoices/{$s->invoice->id}", invoiceEditPayload($s, 400))
        ->assertRedirect('/students');

    $notice = session('payment_notice');

    expect((float) $s->invoice->fresh()->amountPaid)->toBe(1000.0, 'Nothing saved before the confirmation.')
        ->and($s->wallet('Math'))->toBe(500.0)
        ->and($notice['title'])->toBe('Enregistrer cette modification ?')
        ->and($notice['actions'][0]['method'])->toBe('put')
        ->and($notice['actions'][0]['data']['confirm_wallet_debit'])->toBeTrue()
        ->and((float) $notice['actions'][0]['data']['amountPaid'])->toBe(400.0, 'The button carries the edit back.');

    // The button resubmits exactly what it carries.
    $this->actingAs(admin())->from('/students')
        ->put($notice['actions'][0]['url'], $notice['actions'][0]['data'])
        ->assertSessionHasNoErrors();

    expect((float) $s->invoice->fresh()->amountPaid)->toBe(400.0)
        ->and($s->wallet('Math'))->toBe(200.0, 'The teacher keeps the share of what was actually paid.');
});

test('raising the amount paid never asks', function () {
    $s = PaymentScenario::make(['Math' => 50]);
    $s->bill(months: ['2026-08'], total: 1000, paid: 400, billDate: '2026-08-01');

    $this->actingAs(admin())->from('/students')
        ->put("/invoices/{$s->invoice->id}", invoiceEditPayload($s, 1000))
        ->assertSessionMissing('payment_notice');

    expect((float) $s->invoice->fresh()->amountPaid)->toBe(1000.0)
        ->and($s->wallet('Math'))->toBe(500.0);
});

test('a rejected invoice explains every problem at once, not one per attempt', function () {
    // Two teachers both resolve to 0% — the clerk should see both, and stop discovering
    // them one form submission at a time.
    $s = PaymentScenario::make(
        percentages: ['Math' => 100],
        teacherSubjects: ['Math', 'Physique', 'SVT'],
    );

    $s->bill(months: ['2026-08'], total: 1000, paid: 1000);

    $notice = PaymentNotice::fromProcessingErrors($s->lastResult['errors']);

    expect($notice)->not->toBeNull()
        ->and($notice->toArray()['tone'])->toBe('error')
        ->and($notice->toArray()['messages'])->toHaveCount(2, 'Both underpaid teachers must be listed.');
});
