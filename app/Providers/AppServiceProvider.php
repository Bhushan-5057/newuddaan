<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\URL;
use App\Models\Transaction;
use App\Models\AdvanceInfo;
use App\Models\WalletType;
use App\Models\KycDetail;
use App\Models\Order;
use App\Models\FranchiseOrder;
use App\Models\TransactionFranchise;
use App\Models\Category;
use App\Models\NoticeBoard;
use App\Models\Support;
use Illuminate\Pagination\Paginator;

use Illuminate\Support\Facades\Auth;



class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }
    
    


    /**
     * Bootstrap any application services.
     */
    public function boot()
    {
         Paginator::useBootstrapFive();

        try {
            \App\Helpers\InactiveAccountRepair::runOnce();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Inactive account repair skipped', [
                'error' => $e->getMessage(),
            ]);
        }

        // Live HTTPS: keep asset()/url() on https behind Hostinger SSL.
        // Prefer request HTTPS / forwarded proto, not only APP_URL, so admin
        // img src is never http:// (browsers block that as mixed content while
        // opening the same URL in a new tab still works after redirect).
        if (
            str_starts_with((string) config('app.url'), 'https://')
            || (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https')
            || (isset($_SERVER['SERVER_PORT']) && (string) $_SERVER['SERVER_PORT'] === '443')
        ) {
            URL::forceScheme('https');
        }

            View::composer('*', function ($view) {
        if (Auth::check()) {
            $user = Auth::user();
            $kyc = $user->kycDetail;

            // Only the sections a member can actually submit count towards this
            // - see KycDetail::ACTIVE_SECTIONS. The disabled 'personal' section
            // is stuck on 'pending' for everyone, so including it left the menu
            // blinking even for fully approved members.
            $kycState = $kyc ? $kyc->overallState() : 'missing';

            // 'submitted' is still awaiting review, which the menu shows the
            // same way as pending.
            if ($kycState === 'submitted') {
                $kycState = 'pending';
            }

            $view->with('kycState', $kycState);
        }
    });

        // Resolved once per request. This composer fires for every view -
        // layouts, partials and all - so a fresh query here meant several
        // identical SELECTs on each page.
        View::composer('*', function ($view) {
            static $categories = null;

            if ($categories === null) {
                try {
                    $categories = Category::where('status', 1)->get();
                } catch (\Throwable $e) {
                    $categories = collect();
                }
            }

            $view->with('categories', $categories);
        });

        // Website footer "Latest News" from admin News & Events (notice_board)
        View::composer('main.layouts.footer', function ($view) {
            static $footerNewsItems = null;

            if ($footerNewsItems === null) {
                $footerNewsItems = NoticeBoard::where('status', 1)
                    ->whereIn('type', ['marquee', 'popup'])
                    ->orderByDesc('added_on')
                    ->orderByDesc('id')
                    ->limit(10)
                    ->get();
            }

            $view->with('footerNewsItems', $footerNewsItems);
        });
        
        /*
        |----------------------------------------------------------------------
        | Superadmin Layout Data
        |----------------------------------------------------------------------
        */
        View::composer('superadmin.layouts.app', function ($view) {
            $pendingWithdrawalCount = Transaction::where('status', 0)
                ->where('tx_type', 'withdrawal')
                ->where('is_seen', 0)
                ->count();

            $pendingFundRequestCount = Transaction::where('status', 0)
                ->where('tx_type', 'user_deposit')
                ->where('is_seen', 0)
                ->count();

            $view->with([
                'pendingWithdrawalCount' => $pendingWithdrawalCount,
                'pendingFundRequestCount' => $pendingFundRequestCount,
            ]);
        });

        /*
        |----------------------------------------------------------------------
        | Admin Layout Data
        |----------------------------------------------------------------------
        */
        View::composer('admin.layouts.app', function ($view) {
            // Three unseen-pending counters that differ only by tx_type, so one
            // grouped query answers all of them. (The withdrawal count was also
            // being run twice, identically.)
            $unseenPending = Transaction::select('tx_type')
                ->selectRaw('COUNT(*) AS total')
                ->where('status', 0)
                ->where('is_seen', 0)
                ->whereIn('tx_type', ['withdrawal', 'Principal_Withdrawal', 'user_deposit'])
                ->groupBy('tx_type')
                ->pluck('total', 'tx_type');

            $pendingwithdrwalsrequest          = (int) ($unseenPending['withdrawal'] ?? 0);
            $pendingPrincipalwithdrwalsrequest = (int) ($unseenPending['Principal_Withdrawal'] ?? 0);
            $pendingfundrequest                = (int) ($unseenPending['user_deposit'] ?? 0);

            $pendingProductOrdersCount = Order::where('tx_type', 'product')
                                ->where('status', 0)
                                ->count();
         

            $pendingFranchiseOrders = FranchiseOrder::where('status', 0)->count();

            $pendingFranchiseFundRequestCount = TransactionFranchise::where('status', 0)
                ->where('tx_type', 'fund_request')
                ->count();

            // Pending KYC requests. Counts only the sections a member can
            // actually submit - see KycDetail::ACTIVE_SECTIONS.
            $pendingKycCount = KycDetail::whereAnySection('submitted')->count();

            // Open/Pending support tickets awaiting admin action (status 0=Open, 1=Pending).
            $pendingSupportCount = Support::whereIn('status', [0, 1])->count();

            $view->with([
                'pendingwithdrwalsrequest' => $pendingwithdrwalsrequest,
                'pendingPrincipalwithdrwalsrequest' => $pendingPrincipalwithdrwalsrequest,
                'pendingfundrequest'       => $pendingfundrequest,
                'pendingKycCount'          => $pendingKycCount,
                'pendingFranchiseOrders'   => $pendingFranchiseOrders,
                'pendingFranchiseFundRequestCount'   => $pendingFranchiseFundRequestCount,
                'pendingProductOrdersCount'    => $pendingProductOrdersCount,
                'pendingSupportCount'      => $pendingSupportCount,
            ]);
        });

        /*
        |----------------------------------------------------------------------
        | Global Data (Available in ALL Views)
        |----------------------------------------------------------------------
        | Wrapped so artisan/deploy still runs when MySQL credentials are wrong
        | (otherwise every command 500s during boot, including config:clear).
        */
        $RegistrationType = 'generation';
        $incometype = collect();

        try {
            $RegistrationType = AdvanceInfo::where('label', 'reg_type')->value('value') ?: 'generation';

            $incometype = WalletType::where('wallet_type', 'income')
                ->where($RegistrationType, '1')
                ->where('status', true)
                ->get();
        } catch (\Throwable $e) {
            // Keep boot alive; pages that need DB will still error until .env DB is fixed.
            report($e);
        }

        View::share([
            'RegistrationType' => $RegistrationType,
            'incometype'       => $incometype,
        ]);
    }
}
