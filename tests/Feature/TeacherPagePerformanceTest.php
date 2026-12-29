<?php

use App\Models\Invoice;
use App\Models\Membership;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\PaymentScenario;

/*
 * The pages that froze Centre Red City on 29 Dec 2026 (same code here).
 *
 * They ran several queries per invoice, so they got slower with every month billed. The
 * guard is on the SHAPE, not on a duration: the number of queries must not depend on how
 * many invoices a teacher has.
 */
beforeEach(function () {
    Carbon::setTestNow('2026-12-15 10:00:00');
    $this->s = PaymentScenario::make(['Math' => 40]);
    $this->s->bill(['2026-11', '2026-12'], 1000, 1000, '2026-11-05');
    $this->teacher = $this->s->teachers['Math'];
    // The membership form saves teacher ids as text, and these pages look them up as text.
    $this->s->membership->update(['teachers' => [['teacherId' => (string) $this->teacher->id, 'subject' => 'Math']]]);
    $this->admin = User::factory()->create(['role' => 'admin']);
});

afterEach(fn () => Carbon::setTestNow());

function addStudentsTo(PaymentScenario $s, Teacher $teacher, int $count): void
{
    for ($i = 0; $i < $count; $i++) {
        $student = Student::factory()->create();
        $membership = Membership::factory()->create([
            'student_id' => $student->id,
            'offer_id' => $s->offer->id,
            'teachers' => [['teacherId' => (string) $teacher->id, 'subject' => 'Math']],
        ]);
        Invoice::factory()->count(2)->create([
            'membership_id' => $membership->id,
            'student_id' => $student->id,
            'offer_id' => $s->offer->id,
            'billDate' => '2026-12-01',
            'months' => 1,
            'selected_months' => ['2026-12'],
            'totalAmount' => 500,
            'amountPaid' => 500,
            'rest' => 0,
        ]);
    }
}

function queriesFor(Closure $work): int
{
    $n = 0;
    DB::listen(function () use (&$n) {
        $n++;
    });
    $work();
    $counted = $n;

    return $counted;
}

it('runs the same number of queries for 1 student or 13', function (string $page) {
    $url = str_replace('{id}', $this->teacher->id, $page);
    $visit = fn () => $this->actingAs($this->admin)->get($url)->assertOk();

    // Same shape of data in both measurements; the first visit warms one-off lookups.
    addStudentsTo($this->s, $this->teacher, 1);
    $visit();
    $few = queriesFor($visit);

    addStudentsTo($this->s, $this->teacher, 12);
    $many = queriesFor($visit);

    expect($many)->toBe($few);
})->with([
    'teacher page' => '/teachers/{id}',
    'monthly earnings report' => '/teacher-earnings-report?month=2026-12',
    'invoice breakdown' => '/teacher-invoice-breakdown?teacher_id={id}&month=2026-12&per_page=100',
]);
