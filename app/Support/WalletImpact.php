<?php

namespace App\Support;

use App\Models\Teacher;
use App\Models\TeacherWalletEntry;
use Illuminate\Support\Facades\DB;

/**
 * What an action does to the teachers' wallets, measured from the ledger.
 *
 * Every wallet movement writes a teacher_wallet_entries row, so the net movement
 * of an action is simply the rows it wrote. Measuring the ledger — instead of
 * re-deriving the figures in a separate "preview" — means the confirmation dialog
 * and the action itself can never disagree: they ARE the same code.
 *
 * simulate() runs the action inside a savepoint and rolls it back; measure() runs
 * it for real. Both return the same shape:
 *
 *   [
 *     'teachers' => [ ['teacher_id', 'teacher_name', 'net', 'wallet_after'], ... ],
 *     'debited'  => float  // sum of the negative nets, as a positive number
 *     'credited' => float  // sum of the positive nets
 *   ]
 *
 * Nets are per teacher, so a reversal immediately re-credited by a reprocess (a
 * kept teacher during a membership edit) nets to zero and is not reported.
 */
class WalletImpact
{
    /**
     * Run $action in a savepoint, measure it, and roll it back. Nothing persists.
     *
     * Callers must re-read any model they hold afterwards: the rollback restores
     * the rows, not the PHP objects.
     *
     * @param  callable(): mixed  $action
     * @return array{teachers: array<int, array<string, mixed>>, debited: float, credited: float}
     */
    public static function simulate(callable $action): array
    {
        DB::beginTransaction();

        try {
            return self::measure($action);
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Run $action for real and report what it moved.
     *
     * @param  callable(): mixed  $action
     * @param  mixed  $result  receives the action's return value
     * @return array{teachers: array<int, array<string, mixed>>, debited: float, credited: float}
     */
    public static function measure(callable $action, mixed &$result = null): array
    {
        $since = (int) (TeacherWalletEntry::max('id') ?? 0);

        $result = $action();

        return self::since($since);
    }

    /**
     * Ledger movements written after entry id $since, netted per teacher.
     *
     * @return array{teachers: array<int, array<string, mixed>>, debited: float, credited: float}
     */
    public static function since(int $since): array
    {
        $nets = TeacherWalletEntry::where('id', '>', $since)
            ->selectRaw('teacher_id, SUM(amount) AS net')
            ->groupBy('teacher_id')
            ->pluck('net', 'teacher_id');

        $teachers = Teacher::withTrashed()->whereIn('id', $nets->keys())->get()->keyBy('id');

        $rows = [];
        $debited = 0.0;
        $credited = 0.0;

        foreach ($nets as $teacherId => $net) {
            $net = round((float) $net, 2);

            if (abs($net) < 0.01) {
                continue;
            }

            $teacher = $teachers->get($teacherId);

            $rows[] = [
                'teacher_id' => (int) $teacherId,
                'teacher_name' => $teacher ? trim($teacher->first_name.' '.$teacher->last_name) : '',
                'net' => $net,
                'wallet_after' => $teacher ? round((float) $teacher->wallet, 2) : null,
            ];

            $net < 0 ? $debited += -$net : $credited += $net;
        }

        // Losers first: the dialog leads with the money being taken.
        usort($rows, fn ($a, $b) => $a['net'] <=> $b['net']);

        return [
            'teachers' => $rows,
            'debited' => round($debited, 2),
            'credited' => round($credited, 2),
        ];
    }

    /** Whether any teacher ends up with less than before. */
    public static function takesMoney(array $impact): bool
    {
        return ($impact['debited'] ?? 0) >= 0.01;
    }

    /** Whether the action moves any money at all. */
    public static function movesMoney(array $impact): bool
    {
        return ($impact['teachers'] ?? []) !== [];
    }

    /**
     * Write the confirmation to the activity log, next to the entity it touched.
     * Only when money was actually taken — a confirmation that moved nothing is
     * not worth a line.
     */
    public static function logConfirmation(\Illuminate\Database\Eloquent\Model $subject, array $impact, string $action, ?string $mode = null): void
    {
        if (! self::takesMoney($impact)) {
            return;
        }

        activity()
            ->causedBy(auth()->user())
            ->performedOn($subject)
            ->withProperties(self::auditTrail($impact, $action, $mode))
            ->log('Retrait portefeuille confirmé : '.$action.' '.class_basename($subject).' ('.$subject->getKey().')');
    }

    /**
     * The trace written to the activity log when someone confirms a debit: who
     * pressed the button, as which role, and what it took from whom.
     *
     * @return array<string, mixed>
     */
    public static function auditTrail(array $impact, string $action, ?string $mode = null): array
    {
        $user = auth()->user();

        return array_filter([
            'action' => $action,
            'mode' => $mode,
            'confirmed_by' => $user?->id,
            'confirmed_by_name' => $user?->name,
            'confirmed_by_role' => $user?->role,
            'confirmed_at' => now()->toDateTimeString(),
            'teachers' => array_map(fn ($row) => [
                'teacher_id' => $row['teacher_id'],
                'net' => $row['net'],
                'wallet_after' => $row['wallet_after'],
            ], $impact['teachers'] ?? []),
            'debited' => $impact['debited'] ?? 0,
            'credited' => $impact['credited'] ?? 0,
        ], fn ($v) => $v !== null);
    }
}
