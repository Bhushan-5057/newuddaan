<?php

namespace App\Console\Commands;

use App\Helpers\UserHelper;
use App\Models\AdminPowerBusiness;
use App\Models\MatchingBonusHistory;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserWallet;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Binary matching closing — combined BV legs:
 * floor(min(L, R) / 10) × ₹100 (cap ₹200000).
 */
class MatchingClosing extends Command
{
    protected $signature = 'matching:closing';

    protected $description = 'Run binary matching closing on combined topup+retopup BV (₹100 per 10 BV pair)';

    public function handle(): int
    {
        $pairValue = 10;
        $pairIncome = 100;
        $capping = 200000;
        $source = 'binary_topup';

        $this->info('Matching closing: combined BV @ ₹100 / 10 BV');

        $legsTopup = UserHelper::allTeamBusinessVolumesByType('topup');
        $legsRetopup = UserHelper::allTeamBusinessVolumesByType('retopup');

        $powerRows = AdminPowerBusiness::whereIn('matching_type', ['topup', 'retopup'])
            ->selectRaw('user_id, position, SUM(bv_amount) AS bv')
            ->groupBy('user_id', 'position')
            ->toBase()
            ->get();

        $power = [];
        foreach ($powerRows as $row) {
            $uid = (int) $row->user_id;
            $power[$uid][(int) $row->position] = (float) ($power[$uid][(int) $row->position] ?? 0) + (float) $row->bv;
        }

        $users = User::where('status', 1)->where('is_free_id', 0)->pluck('id');
        $credited = 0;

        foreach ($users as $userId) {
            $userId = (int) $userId;
            if (!UserHelper::canEarnIncome($userId)) {
                continue;
            }
            $totalLeft = (float) (($legsTopup[$userId][1] ?? 0) + ($legsRetopup[$userId][1] ?? 0) + ($power[$userId][1] ?? 0));
            $totalRight = (float) (($legsTopup[$userId][2] ?? 0) + ($legsRetopup[$userId][2] ?? 0) + ($power[$userId][2] ?? 0));

            // Lifetime pairs already closed (any matching_type).
            $usedPairs = (float) MatchingBonusHistory::where('user_id', $userId)->sum('matched_pairs');
            $usedBusiness = $usedPairs * $pairValue;

            $matchingBusiness = min($totalLeft, $totalRight);
            $eligibleBusiness = max(0, $matchingBusiness - $usedBusiness);
            $pairs = (int) floor($eligibleBusiness / $pairValue);
            if ($pairs <= 0) {
                continue;
            }

            $income = $pairs * $pairIncome;
            if ($capping > 0 && $income > $capping) {
                $income = $capping;
                $pairs = (int) floor($income / $pairIncome);
                if ($pairs <= 0) {
                    continue;
                }
                $income = $pairs * $pairIncome;
            }

            $matchedBusiness = $pairs * $pairValue;
            $availableLeft = max(0, $totalLeft - $usedBusiness);
            $availableRight = max(0, $totalRight - $usedBusiness);
            $leftFlush = max(0, $availableLeft - $matchedBusiness);
            $rightFlush = max(0, $availableRight - $matchedBusiness);

            try {
                DB::transaction(function () use (
                    $userId, $source, $pairs, $income, $matchedBusiness, $leftFlush, $rightFlush
                ) {
                    MatchingBonusHistory::create([
                        'user_id' => $userId,
                        'bonus_amount' => $income,
                        'matched_pairs' => $pairs,
                        'matching_type' => 'topup',
                        'matched_business' => $matchedBusiness,
                        'left_flush' => $leftFlush,
                        'right_flush' => $rightFlush,
                        'date' => now()->toDateString(),
                    ]);

                    $wallet = UserWallet::firstOrNew(['u_code' => $userId]);
                    $opening = (float) ($wallet->c5 ?? 0);
                    $closing = $opening + $income;

                    $wallet->c5 = $closing;
                    $wallet->c1 = (float) ($wallet->c1 ?? 0) + $income;
                    $wallet->c23 = $leftFlush;
                    $wallet->c24 = $rightFlush;
                    $wallet->save();

                    Transaction::create([
                        'u_code' => $userId,
                        'tx_type' => 'income',
                        'debit_credit' => 'credit',
                        'source' => $source,
                        'wallet_type' => 'main_wallet',
                        'amount' => $income,
                        'date' => now(),
                        'status' => 1,
                        'open_wallet' => $opening,
                        'closing_wallet' => $closing,
                        'remark' => 'Binary matching (combined) ' . $pairs . ' pairs',
                        'added_on' => now(),
                    ]);
                });
                $credited++;
            } catch (\Throwable $e) {
                Log::error('matching:closing failed', [
                    'user_id' => $userId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->info("Matching closing finished. Credits issued: {$credited}");

        return self::SUCCESS;
    }
}
