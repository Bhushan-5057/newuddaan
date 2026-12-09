<?php

namespace App\Console\Commands;

use App\Helpers\IncomeHelper;
use App\Helpers\UserHelper;
use App\Models\AdminPowerBusiness;
use App\Models\MatchingBonusHistory;
use App\Models\Order;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserWallet;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Align Pair Matching (and optional Self Reference / direct strip) to:
 *   floor(min(L, R) / 10) × ₹100  on combined topup+retopup (+ admin power) BV.
 *
 * Usage:
 *   php artisan income:repair-display --dry-run
 *   php artisan income:repair-display
 *   php artisan income:repair-display --users=25201,27127,NU25113
 *   php artisan income:repair-display --matching-only
 */
class RepairIncomeDisplay extends Command
{
    protected $signature = 'income:repair-display
        {--dry-run : Report changes without writing}
        {--matching-only : Only repair pair matching (skip self-ref / direct strip)}
        {--users= : Optional comma-separated usernames/ids; default = ALL active paid members}';

    protected $description = 'Overwrite Pair Matching for all (or listed) users to floor(min(L,R)/10)×₹100';

    private array $selfReferenceKeys = ['28530', 'NU28603', '28603'];

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $matchingOnly = (bool) $this->option('matching-only');
        $this->info($dry ? 'DRY RUN — no writes' : 'APPLYING repairs');

        if (!$matchingOnly) {
            foreach ($this->resolveUsers($this->selfReferenceKeys) as $user) {
                $this->repairSelfReference($user, $dry);
            }
        }

        $users = $this->usersToRepair();
        $this->info('Pair matching targets: ' . $users->count());

        // Bulk L/R BV — same basis as matching:closing / dashboard formula.
        $legsTopup = UserHelper::allTeamBusinessVolumesByType('topup');
        $legsRetopup = UserHelper::allTeamBusinessVolumesByType('retopup');
        $power = $this->adminPowerByUser();

        $fixed = 0;
        $aligned = 0;
        $overSum = 0.0;
        $underSum = 0.0;

        foreach ($users as $user) {
            $userId = (int) $user->id;
            $left = (float) (($legsTopup[$userId][1] ?? 0) + ($legsRetopup[$userId][1] ?? 0) + ($power[$userId][1] ?? 0));
            $right = (float) (($legsTopup[$userId][2] ?? 0) + ($legsRetopup[$userId][2] ?? 0) + ($power[$userId][2] ?? 0));

            $matchedBv = min($left, $right);
            $pairs = (int) floor($matchedBv / 10);
            $correct = (float) ($pairs * 100);
            if ($correct > 200000) {
                $correct = 200000.0;
                $pairs = (int) floor($correct / 100);
            }

            if (!$matchingOnly) {
                $this->stripDirectReferenceIncome($user, $dry);
            }

            $result = $this->repairPairMatching($user, $dry, $left, $right, $matchedBv, $pairs, $correct);
            if ($result === 'aligned') {
                $aligned++;
            } elseif ($result === 'fixed') {
                $fixed++;
            }
        }

        // Summary vs current active binary txs (after apply should be ~0 mismatches).
        $mismatch = 0;
        foreach ($users as $user) {
            $userId = (int) $user->id;
            $left = (float) (($legsTopup[$userId][1] ?? 0) + ($legsRetopup[$userId][1] ?? 0) + ($power[$userId][1] ?? 0));
            $right = (float) (($legsTopup[$userId][2] ?? 0) + ($legsRetopup[$userId][2] ?? 0) + ($power[$userId][2] ?? 0));
            $correct = min(200000.0, (float) ((int) floor(min($left, $right) / 10) * 100));
            $paid = (float) Transaction::where('u_code', $userId)
                ->where('tx_type', 'income')
                ->whereIn('source', ['binary', 'binary_topup', 'binary_retopup'])
                ->where('status', 1)
                ->sum('amount');
            $delta = $paid - $correct;
            if (abs($delta) < 0.01) {
                continue;
            }
            $mismatch++;
            if ($delta > 0) {
                $overSum += $delta;
            } else {
                $underSum += abs($delta);
            }
        }

        $this->info(sprintf(
            'Done. already_ok=%d need_or_did_fix=%d tx_mismatches_now=%d overpaid_sum=%.2f underpaid_sum=%.2f',
            $aligned,
            $fixed,
            $mismatch,
            $overSum,
            $underSum
        ));

        return self::SUCCESS;
    }

    private function usersToRepair()
    {
        $raw = trim((string) $this->option('users'));
        if ($raw !== '') {
            $keys = array_values(array_filter(array_map('trim', explode(',', $raw))));
            return $this->resolveUsers($keys);
        }

        return User::query()
            ->where('role', 'user')
            ->where('status', 1)
            ->where('is_free_id', 0)
            ->orderBy('id')
            ->get();
    }

    /**
     * @return array<int, array{1?: float, 2?: float}>
     */
    private function adminPowerByUser(): array
    {
        $power = [];
        $rows = AdminPowerBusiness::whereIn('matching_type', ['topup', 'retopup'])
            ->selectRaw('user_id, position, SUM(bv_amount) AS bv')
            ->groupBy('user_id', 'position')
            ->toBase()
            ->get();

        foreach ($rows as $row) {
            $uid = (int) $row->user_id;
            $pos = (int) $row->position;
            $power[$uid][$pos] = (float) ($power[$uid][$pos] ?? 0) + (float) $row->bv;
        }

        return $power;
    }

    private function resolveUsers(array $keys)
    {
        $ids = [];
        $usernames = [];
        foreach ($keys as $key) {
            $key = trim((string) $key);
            if ($key === '') {
                continue;
            }
            $usernames[] = $key;

            if (ctype_digit($key)) {
                $ids[] = (int) $key;
                $usernames[] = 'NU' . $key;
                $usernames[] = 'nu' . $key;
            }

            if (preg_match('/^NU(\d+)$/i', $key, $m)) {
                $ids[] = (int) $m[1];
                $usernames[] = $m[1];
                $usernames[] = 'NU' . $m[1];
            }
        }

        $ids = array_values(array_unique($ids));
        $usernames = array_values(array_unique($usernames));

        return User::query()
            ->where(function ($q) use ($ids, $usernames) {
                if ($ids) {
                    $q->whereIn('id', $ids);
                }
                if ($usernames) {
                    $method = $ids ? 'orWhereIn' : 'whereIn';
                    $q->{$method}('username', $usernames);
                }
            })
            ->get()
            ->unique('id');
    }

    private function repairSelfReference(User $user, bool $dry): void
    {
        $packageBv = (float) Order::where('tx_user_id', $user->id)
            ->where('status', 1)
            ->whereIn('tx_type', ['topup', 'retopup'])
            ->sum('order_bv');

        $hasCashback = Transaction::where('u_code', $user->id)
            ->where(function ($q) {
                $q->where('tx_type', 'cashback_bonus')
                    ->orWhere(function ($inner) {
                        $inner->where('tx_type', 'income')->where('source', 'cashback');
                    });
            })
            ->exists();

        if ($packageBv < 100 || $hasCashback || (int) ($user->is_free_id ?? 0) === 1) {
            return;
        }

        if ($dry) {
            $this->warn(sprintf('[SelfRef] %s would create ledger-only ₹1000', $user->username));
            return;
        }

        IncomeHelper::giveCashbackBonus(
            (object) ['u_code' => $user->id, 'id' => 0],
            $packageBv,
            false
        );
        $this->info(sprintf('[SelfRef] %s created ledger-only ₹1000', $user->username));
    }

    private function stripDirectReferenceIncome(User $user, bool $dry): void
    {
        $directPaid = (float) Transaction::where('u_code', $user->id)
            ->where('tx_type', 'income')
            ->where('source', 'direct')
            ->where('status', 1)
            ->sum('amount');

        if ($directPaid <= 0) {
            return;
        }

        $wallet = UserWallet::firstOrNew(['u_code' => $user->id]);
        $c1 = (float) ($wallet->c1 ?? 0);
        $c3 = (float) ($wallet->c3 ?? 0);

        if ($dry) {
            $this->warn(sprintf(
                '[Direct30] %s would strip ₹%.2f from My Wallet',
                $user->username,
                $directPaid
            ));
            return;
        }

        DB::transaction(function () use ($user, $wallet, $directPaid, $c1, $c3) {
            Transaction::where('u_code', $user->id)
                ->where('tx_type', 'income')
                ->where('source', 'direct')
                ->where('status', 1)
                ->update(['status' => 2]);

            $wallet->c1 = max(0, $c1 - $directPaid);
            $wallet->c3 = max(0, $c3 - $directPaid);
            $wallet->save();
        });

        $this->info(sprintf('[Direct30] %s stripped ₹%.2f', $user->username, $directPaid));
    }

    /**
     * @return string aligned|fixed|skipped
     */
    private function repairPairMatching(
        User $user,
        bool $dry,
        float $left,
        float $right,
        float $matchedBv,
        int $pairs,
        float $correct
    ): string {
        $wallet = UserWallet::firstOrNew(['u_code' => $user->id]);

        $paidMatching = (float) Transaction::where('u_code', $user->id)
            ->where('tx_type', 'income')
            ->whereIn('source', ['binary', 'binary_topup', 'binary_retopup'])
            ->where('status', 1)
            ->sum('amount');

        $c5 = (float) ($wallet->c5 ?? 0);
        $c1 = (float) ($wallet->c1 ?? 0);
        $delta = $correct - $paidMatching;

        if (abs($delta) < 0.01 && abs($c5 - $correct) < 0.01) {
            return 'aligned';
        }

        $this->line(sprintf(
            '[Match] %s L=%.0f R=%.0f formula=%.0f paid=%.0f c5=%.0f delta=%+.0f pairs=%d',
            $user->username,
            $left,
            $right,
            $correct,
            $paidMatching,
            $c5,
            $delta,
            $pairs
        ));

        if ($dry) {
            $this->warn(sprintf(
                '  would set c5=%.2f, adjust c1 by %+.2f (new c1≈%.2f)',
                $correct,
                $delta,
                max(0, $c1 + $delta)
            ));
            return 'fixed';
        }

        DB::transaction(function () use ($user, $wallet, $correct, $delta, $left, $right, $pairs, $c1) {
            Transaction::where('u_code', $user->id)
                ->where('tx_type', 'income')
                ->whereIn('source', ['binary', 'binary_topup', 'binary_retopup'])
                ->where('status', 1)
                ->update(['status' => 2]);

            MatchingBonusHistory::where('user_id', $user->id)->delete();

            if ($correct > 0) {
                MatchingBonusHistory::create([
                    'user_id' => $user->id,
                    'bonus_amount' => $correct,
                    'matched_pairs' => $pairs,
                    'matching_type' => 'topup',
                    'matched_business' => $pairs * 10,
                    'left_flush' => 0,
                    'right_flush' => 0,
                    'date' => now()->toDateString(),
                ]);
            }

            $newC1 = max(0, $c1 + $delta);
            $wallet->c5 = $correct;
            $wallet->c1 = $newC1;
            $wallet->save();

            if ($correct > 0) {
                Transaction::create([
                    'u_code' => $user->id,
                    'tx_type' => 'income',
                    'debit_credit' => 'credit',
                    'source' => 'binary_topup',
                    'wallet_type' => 'main_wallet',
                    'amount' => $correct,
                    'date' => now(),
                    'status' => 1,
                    'open_wallet' => $c1,
                    'closing_wallet' => $newC1,
                    'remark' => sprintf(
                        'Pair Matching overwrite floor(min(L,R)/10)*100 L=%.0f R=%.0f pairs=%d',
                        $left,
                        $right,
                        $pairs
                    ),
                    'added_on' => now(),
                ]);
            }

            Log::info('income:repair-display matching overwrite', [
                'user_id' => $user->id,
                'username' => $user->username,
                'correct' => $correct,
                'delta' => $delta,
                'new_c1' => $newC1,
                'left' => $left,
                'right' => $right,
            ]);
        });

        $this->info(sprintf('  overwritten to ₹%.2f (c1 delta %+.2f)', $correct, $delta));

        return 'fixed';
    }
}
