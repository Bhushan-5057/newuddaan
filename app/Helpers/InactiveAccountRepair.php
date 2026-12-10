<?php

namespace App\Helpers;

use App\Models\AdvanceInfo;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserWallet;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * One-time live/local repair:
 * NU25143 is set inactive, product history is removed, package BV is kept.
 * NU27126 stays inactive; this repair does not change its BV.
 */
class InactiveAccountRepair
{
    private const FLAG = 'repair_nu25143_inactive_v1';

    public static function runOnce(): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;

        if (!Schema::hasTable('users') || !Schema::hasTable('advanced_info') || !Schema::hasTable('orders')) {
            return;
        }

        $flag = AdvanceInfo::where('label', self::FLAG)->value('value');
        if ((string) $flag === 'done') {
            return;
        }

        DB::transaction(function () {
            self::deactivateKeepingBv(['NU25143', '25143']);
            self::keepInactive(['NU27126', '27126']);

            $row = AdvanceInfo::firstOrNew(['label' => self::FLAG]);
            $row->value = 'done';
            $row->status = 1;
            $row->save();
        });
    }

    /**
     * Make the account inactive and clear product purchase history.
     * Topup/retopup rows and wallet BV stay unchanged.
     *
     * @param  array<int, string>  $usernames
     */
    public static function deactivateKeepingBv(array $usernames): void
    {
        $users = User::whereIn('username', $usernames)->get();

        foreach ($users as $user) {
            $wallet = UserWallet::where('u_code', $user->id)->first();
            $bvBefore = (float) ($wallet->c2 ?? 0);
            $packageBvBefore = (float) Order::where('tx_user_id', $user->id)
                ->whereIn('tx_type', ['topup', 'retopup'])
                ->sum('order_bv');

            $productOrders = Order::where('tx_type', 'product')
                ->where(function ($q) use ($user) {
                    $q->where('u_code', $user->id)
                        ->orWhere('u_code', (string) $user->id)
                        ->orWhere('tx_user_id', $user->id)
                        ->orWhere('tx_user_id', (string) $user->id)
                        ->orWhere('tx_user_id', $user->username);
                })
                ->get(['id']);

            $orderIds = $productOrders->pluck('id')->all();

            if (!empty($orderIds)) {
                OrderItem::whereIn('order_id', $orderIds)->delete();
                Transaction::whereIn('order_id', $orderIds)
                    ->whereIn('tx_type', ['product_bv', 'product'])
                    ->delete();
                Order::whereIn('id', $orderIds)->delete();
            }

            $user->status = 0;
            $user->save();

            if ($wallet) {
                $wallet->active_id = 0;
                $wallet->save();
                $wallet->refresh();
            }

            $bvAfter = (float) (optional(UserWallet::where('u_code', $user->id)->first())->c2 ?? 0);
            $packageBvAfter = (float) Order::where('tx_user_id', $user->id)
                ->whereIn('tx_type', ['topup', 'retopup'])
                ->sum('order_bv');

            if (abs($bvAfter - $bvBefore) > 0.001 || abs($packageBvAfter - $packageBvBefore) > 0.001) {
                if ($wallet) {
                    $wallet->c2 = $bvBefore;
                    $wallet->save();
                }
            }

            Log::info('InactiveAccountRepair deactivated member and kept BV', [
                'user_id' => $user->id,
                'username' => $user->username,
                'wallet_bv' => $bvBefore,
                'package_bv' => $packageBvBefore,
                'removed_product_orders' => count($orderIds),
            ]);
        }
    }

    /**
     * Leave an already inactive ID inactive. BV is not modified.
     *
     * @param  array<int, string>  $usernames
     */
    public static function keepInactive(array $usernames): void
    {
        $users = User::whereIn('username', $usernames)->get();

        foreach ($users as $user) {
            if ((int) ($user->status ?? 0) === 1) {
                continue;
            }

            $user->status = 0;
            $user->save();
        }
    }
}
