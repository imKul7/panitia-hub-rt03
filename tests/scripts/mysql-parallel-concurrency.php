<?php

declare(strict_types=1);

/**
 * True OS-level multi-process parallel concurrency test against disposable MySQL 8.0 InnoDB.
 *
 * Executed inside GitHub Actions `mysql-integration` job (never against production).
 * Spawns two independent PHP processes synchronized via a microsecond barrier to hit the
 * exact same InnoDB rows simultaneously and verify SELECT ... FOR UPDATE serialization.
 */

require __DIR__ . '/../../vendor/autoload.php';

$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\{
    CommitteeMember,
    Competition,
    CompetitionRegistration,
    Division,
    EventPeriod,
    ExpenseRequest,
    InventoryItem,
    InventoryMovement,
    Participant,
    Prize,
    PrizeDistribution,
    User,
};
use App\Support\DatabaseReadiness;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (DB::getDriverName() !== 'mysql') {
    fwrite(STDERR, "ERROR: mysql-parallel-concurrency.php requires DB_CONNECTION=mysql, got " . DB::getDriverName() . "\n");
    exit(1);
}

// Worker mode: invoked as `php tests/scripts/mysql-parallel-concurrency.php --worker <scenario> <id> <userId> <barrierTs> <extra>`
if (($argv[1] ?? '') === '--worker') {
    $scenario = $argv[2];
    $targetId = (int) $argv[3];
    $userId = (int) $argv[4];
    $barrierTs = (float) $argv[5];
    $extra = $argv[6] ?? '';

    $waitUs = (int) (($barrierTs - microtime(true)) * 1_000_000);
    if ($waitUs > 0) {
        usleep($waitUs);
    }

    try {
        if ($scenario === 'expense_review') {
            DB::transaction(function () use ($targetId, $userId, $extra): void {
                $locked = ExpenseRequest::lockForUpdate()->findOrFail($targetId);
                if ($locked->status !== 'pending') {
                    throw new RuntimeException('REJECTED_422: Pengajuan ini sudah diputuskan.');
                }
                usleep(40_000); // Hold row lock briefly to force real InnoDB contention
                $locked->update([
                    'status' => $extra,
                    'review_note' => 'Parallel worker ' . $extra,
                    'reviewed_by' => $userId,
                    'reviewed_at' => now(),
                ]);
            });
            echo "COMMIT:$extra\n";
            exit(0);
        }

        if ($scenario === 'participant_register') {
            $participantId = (int) $extra;
            DB::transaction(function () use ($targetId, $participantId, $userId): void {
                $comp = Competition::lockForUpdate()->findOrFail($targetId);
                $registered = CompetitionRegistration::where('competition_id', $comp->id)
                    ->where('status', '!=', 'cancelled')->count();
                if ($comp->quota !== null && $registered >= $comp->quota) {
                    throw new RuntimeException('REJECTED_QUOTA');
                }
                $existing = CompetitionRegistration::where('competition_id', $comp->id)
                    ->where('participant_id', $participantId)->first();
                if ($existing) {
                    throw new RuntimeException('REJECTED_DUPLICATE');
                }
                usleep(40_000);
                CompetitionRegistration::create([
                    'competition_id' => $comp->id,
                    'participant_id' => $participantId,
                    'registered_by' => $userId,
                    'registration_code' => 'RT03-' . strtoupper((string) Str::ulid()),
                    'status' => 'confirmed',
                ]);
            });
            echo "COMMIT:registered\n";
            exit(0);
        }

        if ($scenario === 'prize_distribute') {
            $qty = (int) $extra;
            DB::transaction(function () use ($targetId, $userId, $qty): void {
                $locked = Prize::lockForUpdate()->findOrFail($targetId);
                if ($locked->distributed_quantity + $qty > $locked->quantity) {
                    throw new RuntimeException('REJECTED_STOCK');
                }
                usleep(40_000);
                PrizeDistribution::create([
                    'prize_id' => $locked->id,
                    'recipient_name' => 'Juara Parallel ' . $userId,
                    'quantity' => $qty,
                    'distributed_by' => $userId,
                    'distributed_at' => now(),
                ]);
                $locked->increment('distributed_quantity', $qty);
            });
            echo "COMMIT:distributed\n";
            exit(0);
        }

        if ($scenario === 'inventory_borrow') {
            $qty = (int) $extra;
            DB::transaction(function () use ($targetId, $userId, $qty): void {
                $locked = InventoryItem::lockForUpdate()->findOrFail($targetId);
                if ($locked->quantity_in_use + $qty > $locked->quantity_total) {
                    throw new RuntimeException('REJECTED_STOCK');
                }
                usleep(40_000);
                $locked->increment('quantity_in_use', $qty);
                InventoryMovement::create([
                    'inventory_item_id' => $locked->id,
                    'user_id' => $userId,
                    'movement_type' => 'borrow',
                    'quantity' => $qty,
                    'notes' => 'Parallel borrow',
                ]);
            });
            echo "COMMIT:borrowed\n";
            exit(0);
        }
    } catch (Throwable $e) {
        echo 'REJECTED:' . $e->getMessage() . "\n";
        exit(0);
    }

    fwrite(STDERR, "Unknown worker scenario: {$scenario}\n");
    exit(2);
}

// Coordinator mode
function runPair(string $scenario, array $argsA, array $argsB): array
{
    $barrier = sprintf('%.6f', microtime(true) + 0.35);
    $script = __FILE__;
    $cmds = [
        [PHP_BINARY, $script, '--worker', $scenario, (string) $argsA[0], (string) $argsA[1], $barrier, (string) $argsA[2]],
        [PHP_BINARY, $script, '--worker', $scenario, (string) $argsB[0], (string) $argsB[1], $barrier, (string) $argsB[2]],
    ];

    $procs = [];
    $pipesList = [];
    foreach ($cmds as $i => $cmd) {
        $procs[$i] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (! is_resource($procs[$i])) {
            throw new RuntimeException("Failed to spawn worker {$i}");
        }
        $pipesList[$i] = $pipes;
    }

    $results = [];
    foreach ($procs as $i => $proc) {
        $stdout = trim((string) stream_get_contents($pipesList[$i][1]));
        $stderr = trim((string) stream_get_contents($pipesList[$i][2]));
        fclose($pipesList[$i][1]);
        fclose($pipesList[$i][2]);
        $code = proc_close($proc);
        if ($code !== 0) {
            throw new RuntimeException("Worker {$i} ({$scenario}) exited {$code}: {$stderr}");
        }
        $results[] = $stdout;
    }

    return $results;
}

function assertTrue(bool $cond, string $message): void
{
    if (! $cond) {
        fwrite(STDERR, "ASSERTION FAILED: {$message}\n");
        exit(1);
    }
}

$period = EventPeriod::create([
    'year' => 2099,
    'name' => 'Parallel MySQL Test 2099',
    'tagline' => 'CI InnoDB Concurrency',
    'event_date' => '2099-08-17',
    'status' => 'active',
]);
$div = Division::create([
    'event_period_id' => $period->id,
    'slug' => 'lomba-par-' . Str::lower(Str::random(4)),
    'name' => 'Lomba Parallel',
    'description' => 'CI test',
]);

$u1 = User::create(['name' => 'Ketua Par', 'email' => 'ketua.par.' . Str::random(5) . '@rt03.test', 'password' => 'Parallel#2027', 'is_active' => true]);
$u2 = User::create(['name' => 'Wakil Par', 'email' => 'wakil.par.' . Str::random(5) . '@rt03.test', 'password' => 'Parallel#2027', 'is_active' => true]);

// 1. Parallel Expense Review (Ketua vs Wakil)
$exp = ExpenseRequest::create([
    'event_period_id' => $period->id,
    'division_id' => $div->id,
    'requested_by' => $u1->id,
    'title' => 'Pengajuan Parallel MySQL',
    'amount_requested' => 750000,
    'status' => 'pending',
]);
$r1 = runPair('expense_review', [$exp->id, $u1->id, 'approved'], [$exp->id, $u2->id, 'rejected']);
$commits1 = count(array_filter($r1, static fn (string $s) => str_starts_with($s, 'COMMIT:')));
$rejects1 = count(array_filter($r1, static fn (string $s) => str_starts_with($s, 'REJECTED:')));
$exp->refresh();
assertTrue($commits1 === 1 && $rejects1 === 1, 'Expense review parallel must yield 1 commit + 1 reject, got: ' . json_encode($r1));
assertTrue(in_array($exp->status, ['approved', 'rejected'], true), 'Expense final status must be finalized');
echo "[PASS] Parallel MySQL Expense Review: " . implode(' | ', $r1) . "\n";

// 2. Parallel Duplicate Participant Registration (quota 1)
$comp = Competition::create([
    'event_period_id' => $period->id,
    'name' => 'Tarik Tambang Parallel',
    'category' => 'Dewasa',
    'quota' => 1,
    'is_published' => true,
]);
$participant = Participant::create([
    'event_period_id' => $period->id,
    'created_by' => $u1->id,
    'full_name' => 'Peserta Parallel RT03',
]);
$r2 = runPair('participant_register', [$comp->id, $u1->id, $participant->id], [$comp->id, $u2->id, $participant->id]);
$commits2 = count(array_filter($r2, static fn (string $s) => str_starts_with($s, 'COMMIT:')));
$rejects2 = count(array_filter($r2, static fn (string $s) => str_starts_with($s, 'REJECTED:')));
$regCount = CompetitionRegistration::where('competition_id', $comp->id)->where('participant_id', $participant->id)->count();
assertTrue($commits2 === 1 && $rejects2 === 1 && $regCount === 1, 'Participant parallel registration must yield 1 row, got: ' . json_encode($r2));
echo "[PASS] Parallel MySQL Participant Registration: " . implode(' | ', $r2) . "\n";

// 3. Parallel Prize Distribution (stock 3, each requests 2)
$prize = Prize::create([
    'event_period_id' => $period->id,
    'created_by' => $u1->id,
    'title' => 'Piala Parallel',
    'quantity' => 3,
    'distributed_quantity' => 0,
]);
$r3 = runPair('prize_distribute', [$prize->id, $u1->id, 2], [$prize->id, $u2->id, 2]);
$commits3 = count(array_filter($r3, static fn (string $s) => str_starts_with($s, 'COMMIT:')));
$rejects3 = count(array_filter($r3, static fn (string $s) => str_starts_with($s, 'REJECTED:')));
$prize->refresh();
assertTrue($commits3 === 1 && $rejects3 === 1 && (int) $prize->distributed_quantity === 2, 'Prize parallel distribution must keep stock non-negative, got: ' . json_encode($r3));
echo "[PASS] Parallel MySQL Prize Distribution: " . implode(' | ', $r3) . "\n";

// 4. Parallel Inventory Borrow (stock 2, each borrows 2)
$inv = InventoryItem::create([
    'event_period_id' => $period->id,
    'created_by' => $u1->id,
    'name' => 'Sound System Parallel',
    'quantity_total' => 2,
    'quantity_in_use' => 0,
]);
$r4 = runPair('inventory_borrow', [$inv->id, $u1->id, 2], [$inv->id, $u2->id, 2]);
$commits4 = count(array_filter($r4, static fn (string $s) => str_starts_with($s, 'COMMIT:')));
$rejects4 = count(array_filter($r4, static fn (string $s) => str_starts_with($s, 'REJECTED:')));
$inv->refresh();
assertTrue($commits4 === 1 && $rejects4 === 1 && (int) $inv->quantity_in_use === 2, 'Inventory parallel borrow must keep available >= 0, got: ' . json_encode($r4));
echo "[PASS] Parallel MySQL Inventory Borrow: " . implode(' | ', $r4) . "\n";

// 5. Verify permanent DB config error fails closed (throws on attempt 1, never swallowed)
config()->set('database.connections.mysql.password', 'WRONG_CI_PASSWORD_FAIL_CLOSED');
DB::purge('mysql');
$threwPermanent = false;
try {
    DatabaseReadiness::waitUntilReady(5000);
} catch (Throwable $e) {
    $threwPermanent = ! DatabaseReadiness::isTransientConnectionError($e);
}
assertTrue($threwPermanent, 'Permanent MySQL auth error must throw immediately (fail closed) without being classified as transient');
echo "[PASS] Permanent MySQL Auth Error Fail-Closed Verified\n";
