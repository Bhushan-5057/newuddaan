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
 * One-time live/local repair for NU25143:
 * inactive, product history removed, and the personal 100 BV removed
 * so an inactive ID does not still show a completed package.
 */
class InactiveAccountRepair
{
    private const FLAG = 'repair_nu25143_inactive_v2';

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
            self::removePersonalBv(['NU25143', '25143']);
            self::keepInactive(['NU27126', '27126']);

            $row = AdvanceInfo::firstOrNew(['label' => self::FLAG]);
            $row->value = 'done';
            $row->status = 1;
            $row->save();
        });
    }

    /**
     * Make the account inactive and clear product purchase history.
     *
     * @param  array<int, string>  $usernames
     */
    public static function deactivateKeepingBv(array $usernames): void
    {
        $users = User::whereIn('username', $usernames)->get();

        foreach ($users as $user) {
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

            $wallet = UserWallet::where('u_code', $user->id)->first();
            if ($wallet) {
                $wallet->active_id = 0;
                $wallet->save();
            }

            Log::info('InactiveAccountRepair deactivated member and cleared product history', [
                'user_id' => $user->id,
                'username' => $user->username,
                'removed_product_orders' => count($orderIds),
            ]);
        }
    }

    /**
     * Remove the member's own package BV (topup/retopup) and wallet BV.
     * Also clears the 100 BV self-reference credit that package created.
     *
     * @param  array<int, string>  $usernames
     */
    public static function removePersonalBv(array $usernames): void
    {
        $users = User::whereIn('username', $usernames)->get();

        foreach ($users as $user) {
            $packageOrders = Order::whereIn('tx_type', ['topup', 'retopup'])
                ->where(function ($q) use ($user) {
                    $q->where('tx_user_id', $user->id)
                        ->orWhere('tx_user_id', (string) $user->id)
                        ->orWhere('tx_user_id', $user->username)
                        ->orWhere('u_code', $user->id)
                        ->orWhere('u_code', (string) $user->id);
                })
                ->get(['id', 'order_bv']);

            $packageBv = (float) $packageOrders->sum('order_bv');
            $orderIds = $packageOrders->pluck('id')->all();

            if (!empty($orderIds)) {
                Order::whereIn('id', $orderIds)->delete();
            }

            $cashbacks = Transaction::where('u_code', $user->id)
                ->where(function ($q) {
                    $q->where('tx_type', 'cashback_bonus')
                        ->orWhere(function ($inner) {
                            $inner->where('tx_type', 'income')
                                ->where('source', 'cashback');
                        });
                })
                ->get(['id', 'amount']);

            $cashbackAmount = (float) $cashbacks->sum('amount');
            if ($cashbacks->isNotEmpty()) {
                Transaction::whereIn('id', $cashbacks->pluck('id')->all())->delete();
            }

            $wallet = UserWallet::where('u_code', $user->id)->first();
            if ($wallet) {
                $wallet->c2 = 0;
                $wallet->active_id = 0;
                if ($cashbackAmount > 0) {
                    $wallet->c1 = max(0, (float) ($wallet->c1 ?? 0) - $cashbackAmount);
                    $wallet->c3 = max(0, (float) ($wallet->c3 ?? 0) - $cashbackAmount);
                    $wallet->c28 = max(0, (float) ($wallet->c28 ?? 0) - $cashbackAmount);
                }
                $wallet->save();
            }

            $user->status = 0;
            $user->bonus_status = 0;
            $user->save();

            Log::info('InactiveAccountRepair removed personal BV', [
                'user_id' => $user->id,
                'username' => $user->username,
                'removed_package_bv' => $packageBv,
                'removed_package_orders' => count($orderIds),
                'removed_cashback' => $cashbackAmount,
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
