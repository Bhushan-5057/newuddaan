<?php

namespace App\Console\Commands;

use App\Helpers\IncomeHelper;
use App\Helpers\UserHelper;
use App\Models\MatchingBonusHistory;
use App\Models\Order;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserWallet;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Live repair:
 * 1) Strip mistaken 30% Reference (source=direct) from My Wallet
 * 2) Overwrite Pair Matching to floor(min(L,R)/10)×₹100 on combined BV
 *
 * Usage:
 *   php artisan income:repair-display
 *   php artisan income:repair-display --dry-run
 */
class RepairIncomeDisplay extends Command
{
    protected $signature = 'income:repair-display {--dry-run : Report changes without writing}';

    protected $description = 'Remove old 30% direct from wallets and overwrite Pair Matching to BV×₹100 formula';

    private array $selfReferenceKeys = ['28530', 'NU28603', '28603'];

    private array $matchingKeys = [
        '28046', '28562', '25201', '27127', '25877', '25140', 'NU25113', '25113',
    ];

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $this->info($dry ? 'DRY RUN — no writes' : 'APPLYING repairs');

        foreach ($this->resolveUsers($this->selfReferenceKeys) as $user) {
            $this->repairSelfReference($user, $dry);
        }

        // Matching list also gets 30% wallet strip + matching overwrite
        foreach ($this->resolveUsers($this->matchingKeys) as $user) {
            $this->stripDirectReferenceIncome($user, $dry);
            $this->repairPairMatching($user, $dry);
        }

        $this->info('Done.');

        return self::SUCCESS;
    }

    private function resolveUsers(array $keys)
    {
        $ids = [];
        $usernames = [];
        foreach ($keys as $key) {
            $key = trim((string) $key);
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

        $this->line(sprintf(
            '[SelfRef] %s (id=%d) BV=%.2f cashback=%s',
            $user->username,
            $user->id,
            $packageBv,
            $hasCashback ? 'yes' : 'MISSING'
        ));

        if ($packageBv < 100 || $hasCashback || (int) ($user->is_free_id ?? 0) === 1) {
            return;
        }

        if ($dry) {
            $this->warn('  would create ledger-only Self Reference ₹1000');
            return;
        }

        IncomeHelper::giveCashbackBonus(
            (object) ['u_code' => $user->id, 'id' => 0],
            $packageBv,
            false
        );
        $this->info('  created ledger-only Self Reference ₹1000');
    }

    /**
     * Remove mistaken 30% Reference Income credits from My Wallet.
     */
    private function stripDirectReferenceIncome(User $user, bool $dry): void
    {
        $directPaid = (float) Transaction::where('u_code', $user->id)
            ->where('tx_type', 'income')
            ->where('source', 'direct')
            ->where('status', 1)
            ->sum('amount');

        $wallet = UserWallet::firstOrNew(['u_code' => $user->id]);
        $c1 = (float) ($wallet->c1 ?? 0);
        $c3 = (float) ($wallet->c3 ?? 0);

        $this->line(sprintf(
            '[Direct30] %s (id=%d) direct_tx=%.2f c1=%.2f c3=%.2f',
            $user->username,
            $user->id,
            $directPaid,
            $c1,
            $c3
        ));

        if ($directPaid <= 0) {
            $this->info('  no active 30% direct credits');
            return;
        }

        if ($dry) {
            $this->warn(sprintf(
                '  would void direct txs and reduce c1 by %.2f (new c1≈%.2f)',
                $directPaid,
                max(0, $c1 - $directPaid)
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

        $this->info(sprintf('  stripped 30%% direct ₹%.2f from My Wallet', $directPaid));
    }

    private function repairPairMatching(User $user, bool $dry): void
    {
        // Reload wallet after possible direct strip
        $wallet = UserWallet::firstOrNew(['u_code' => $user->id]);

        $expected = UserHelper::expectedPairMatchingIncome((int) $user->id);
        $correct = (float) $expected['total'];

        $paidMatching = (float) Transaction::where('u_code', $user->id)
            ->where('tx_type', 'income')
            ->whereIn('source', ['binary', 'binary_topup', 'binary_retopup'])
            ->where('status', 1)
            ->sum('amount');

        $c5 = (float) ($wallet->c5 ?? 0);
        $c1 = (float) ($wallet->c1 ?? 0);
        $delta = $correct - $paidMatching;

        $this->line(sprintf(
            '[Match] %s (id=%d) L=%.0f R=%.0f matched=%.0f expected=%.2f paid_tx=%.2f c5=%.2f c1=%.2f delta=%+.2f pairs=%d',
            $user->username,
            $user->id,
            $expected['left'] ?? 0,
            $expected['right'] ?? 0,
            $expected['matched_bv'] ?? 0,
            $correct,
            $paidMatching,
            $c5,
            $c1,
            $delta,
            $expected['topup_pairs']
        ));

        if (abs($delta) < 0.01 && abs($c5 - $correct) < 0.01) {
            $this->info('  already aligned');
            return;
        }

        if ($dry) {
            $this->warn(sprintf(
                '  would set c5=%.2f, adjust c1 by %+.2f (new c1≈%.2f)',
                $correct,
                $delta,
                max(0, $c1 + $delta)
            ));
            return;
        }

        DB::transaction(function () use ($user, $wallet, $correct, $delta, $expected, $c1) {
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
                    'matched_pairs' => $expected['topup_pairs'],
                    'matching_type' => 'topup',
                    'matched_business' => $expected['topup_pairs'] * 10,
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
                        $expected['left'] ?? 0,
                        $expected['right'] ?? 0,
                        $expected['topup_pairs']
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
                'left' => $expected['left'] ?? null,
                'right' => $expected['right'] ?? null,
            ]);
        });

        $this->info(sprintf('  overwritten to matching ₹%.2f (c1 delta %+.2f)', $correct, $delta));
    }
}
