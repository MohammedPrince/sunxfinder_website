<?php

namespace App\Repositories\Admin;

use App\Jobs\SendCustomerAccountStatusEmail;
use App\Mail\CompanyJoinRequestMail;
use App\Mail\CompanyRequestWaitingMail;
use App\Mail\CompanyProjectStalledMail;
use App\Models\ActivityLog;
use App\Models\ArchivedItem;
use App\Models\Admin;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use App\Repositories\OtpRepository;
use App\Support\ActivityLogger;
use App\Support\ApkDownload;
use App\Support\DatabaseBackup;
use App\Support\LegalDefaults;
use App\Models\LegalSection;
use App\Models\Appliance;
use App\Models\ApplianceGroup;
use App\Models\AppVersion;
use App\Models\AppSlider;
use App\Models\HomeSection;
use App\Models\CompanyCarousel;
use App\Models\CompanyQuotation;
use App\Models\CustomerComplaint;
use App\Models\ApiEndpoint;
use App\Models\Customer;
use App\Models\CustomerTermsAcceptance;
use App\Models\Project;
use App\Models\ProjectCancellation;
use App\Mail\CompanyOfferDecisionMail;
use App\Support\OfferWithdrawal;
use App\Support\WhatsApp;
use App\Models\CustomerNotification;
use App\Models\Notification;
use App\Models\NotificationSchedule;
use App\Models\NotificationScheduleRun;
use App\Models\NotificationScheduleMessage;
use App\Models\PackageOffer;
use App\Repositories\PackageOfferRepository;
use App\Models\Product;
use App\Models\ProductSpec;
use App\Models\Quote;
use App\Models\Rating;
use App\Models\RatingQuestion;
use App\Models\RatingValue;
use App\Models\Setting;
use App\Models\SolarCompany;
use App\Models\SentEmail;
use App\Models\Supplier;
use App\Models\Visitor;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use App\Support\ReportPeriod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;
use Illuminate\Validation\ValidationException;
use Illuminate\Database\Eloquent\Builder;
use App\Models\CustomerDeviceToken;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Messaging\CloudMessage;
use App\Helpers\Helper;
use Kreait\Firebase\Messaging\Notification as FcmNotification;
use App\Models\AdSale;
use App\Support\AdTracker;
use App\Support\BusinessStats;

class AdminRepository
{
    protected OtpRepository $otpRepository;

    public function __construct(OtpRepository $otpRepository)
    {
        $this->otpRepository = $otpRepository;
    }

    //Password Recovery Start

    public function adminEmailExists(string $email): bool
    {
        return Admin::query()->where('email', $email)->exists();
    }

    public function sendPasswordResetOtp(string $email, string $locale = 'en'): array
    {
        $admin = Admin::query()->where('email', $email)->first();

        if (!$admin) {
            return ['success' => false, 'message' => 'No administrator account is registered with this email.'];
        }

        return $this->otpRepository->sendPasswordResetCode(
            'admin',
            $email,
            (string) $admin->username,
            'administrator',
            $locale
        );
    }

    public function resetPasswordWithOtp(string $email, string $code, string $password): array
    {
        $check = $this->otpRepository->verifyPasswordResetCode('admin', $email, $code);

        if (!$check['success']) {
            return $check;
        }

        $admin = Admin::query()->where('email', $email)->first();

        if (!$admin) {
            return ['success' => false, 'message' => 'No administrator account is registered with this email.'];
        }

        // The "hashed" cast hashes the new password; a new remember token signs out other devices.
        $admin->password = $password;
        $admin->setRememberToken(Str::random(60));
        $admin->save();

        $this->otpRepository->consume($check['otp']);

        return ['success' => true, 'message' => 'Your password has been reset. Sign in with your new password.'];
    }

    //Password Recovery End

    //Dashboard Start

    public function getDashboardData(): array
    {
        $thisMonth = now()->startOfMonth();
        $lastMonth = now()->subMonthNoOverflow()->startOfMonth();

        // Percentage change of records created this month against last month.
        $monthlyChange = function (string $modelClass) use ($thisMonth, $lastMonth): ?int {
            $current = $modelClass::query()->where('created_at', '>=', $thisMonth)->count();
            $previous = $modelClass::query()
                ->whereBetween('created_at', [$lastMonth, $thisMonth])
                ->count();

            return $previous > 0
                ? (int) round(($current - $previous) / $previous * 100)
                : null;
        };

        $companyCounts = SolarCompany::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $companies = [
            'total' => (int) $companyCounts->sum(),
            'approved' => (int) ($companyCounts['approved'] ?? 0),
            'pending' => (int) ($companyCounts['pending'] ?? 0),
            'new_this_month' => SolarCompany::query()->where('created_at', '>=', $thisMonth)->count(),
            'change' => $monthlyChange(SolarCompany::class),
        ];
        // Rejected and any other non-approved, non-pending status.
        $companies['other'] = $companies['total'] - $companies['approved'] - $companies['pending'];

        $quotes = [
            'total' => Quote::query()->count(),
            'pending' => Quote::query()->where('status', 'pending')->count(),
            'change' => $monthlyChange(Quote::class),
        ];

        $customers = [
            'total' => $this->customerAccountCount(),
            'active' => $this->activeCustomerAccountCount(),
            'change' => $monthlyChange(Customer::class),
        ];

        // Daily activity for the last 7 days, including today.
        $start = now()->subDays(6)->startOfDay();

        $perDay = fn(string $modelClass) => $modelClass::query()
            ->where('created_at', '>=', $start)
            ->selectRaw('DATE(created_at) as day, COUNT(*) as total')
            ->groupBy('day')
            ->pluck('total', 'day');

        $requestsPerDay = $perDay(Quote::class);
        $companiesPerDay = $perDay(SolarCompany::class);

        $activity = [];

        for ($i = 0; $i < 7; $i++) {
            $date = $start->copy()->addDays($i);
            $key = $date->toDateString();

            $activity[] = [
                'label' => $date->format('D'),
                'date' => $date->format('d M'),
                'requests' => (int) ($requestsPerDay[$key] ?? 0),
                'companies' => (int) ($companiesPerDay[$key] ?? 0),
            ];
        }

        $latestCompanies = SolarCompany::query()
            ->latest('created_at')
            ->latest('id')
            ->limit(5)
            ->get(['id', 'name', 'username', 'city', 'status', 'is_verified', 'is_active', 'created_at']);

        $topVisitorCountryRow = Visitor::query()
            ->whereNotNull('country')
            ->selectRaw('country, COUNT(*) as visitors')
            ->groupBy('country')
            ->orderByDesc('visitors')
            ->orderBy('country')
            ->first();

        $topVisitorCountry = null;
        if ($topVisitorCountryRow) {
            $countryCode = strtoupper($topVisitorCountryRow->country);
            $countryName = class_exists(\Locale::class)
                ? \Locale::getDisplayRegion('en_' . $countryCode, 'en')
                : '';

            $topVisitorCountry = [
                'name' => $countryName && $countryName !== $countryCode ? $countryName : $countryCode,
                'code' => $countryCode,
                'visitors' => (int) $topVisitorCountryRow->visitors,
            ];
        }

        return [
            'companies' => $companies,
            'quotes' => $quotes,
            'customers' => $customers,
            'activity' => $activity,
            'latestCompanies' => $latestCompanies,
            'topVisitorCountry' => $topVisitorCountry,
            // Money, ads, complaints and ratings for the second row of cards.
            'ads' => BusinessStats::advertising($thisMonth, now()),
            'packageOffers' => BusinessStats::packageOffers($thisMonth, now()),
            'ratings' => BusinessStats::ratingOverall(),
            'complaints' => [
                'open' => CustomerComplaint::query()->where('status', 'pending')->count(),
                'this_month' => CustomerComplaint::query()->where('created_at', '>=', $thisMonth)->count(),
            ],
        ];
    }

    /**
     * Top bar: items that need an admin's action, plus today's activity.
     * Runs on every admin page, so it only does a few count queries.
     */
    public function getTopbarData(): array
    {
        $today = now()->startOfDay();

        // The top bar sorts by count; this order breaks ties.
        $attention = [
            [
                'label' => 'Ad requests from companies',
                'hint' => 'Set the price and dates, then ask for payment.',
                'count' => AdSale::query()->where('status', 'requested')->count(),
                'url' => route('admin.ad-sales.index', ['status' => 'requested']),
                'tone' => 'orange',
            ],
            [
                'label' => 'Ads ending within ' . AdSale::ENDING_SOON_DAYS . ' days',
                'hint' => 'Offer the company a renewal before the ad stops.',
                'count' => AdSale::query()->endingSoon()->count(),
                'url' => route('admin.ad-sales.index', ['ending' => 1]),
                'tone' => 'blue',
            ],
            [
                'label' => 'Customers waiting for approval',
                'hint' => 'New sign-ups who cannot log in to the app until approved.',
                'count' => Customer::query()->where('status', 'pending')->count(),
                'url' => route('admin.customers.index', ['status' => 'pending']),
                'tone' => 'orange',
            ],
            [
                'label' => 'Companies waiting for approval',
                'hint' => 'Review their details and approve or reject.',
                'count' => SolarCompany::query()->where('status', 'pending')->count(),
                'url' => route('admin.companies.index'),
                'tone' => 'orange',
            ],
            [
                'label' => 'Companies asking to cancel a job',
                'hint' => 'Work already started, or the company withdrew too often. Approve or reject.',
                'count' => ProjectCancellation::query()->where('status', ProjectCancellation::REQUESTED)->count(),
                'url' => route('admin.cancellations.index', ['status' => ProjectCancellation::REQUESTED]),
                'tone' => 'red',
            ],
            [
                'label' => 'Requests with no offers yet',
                'hint' => 'Customers waiting for a company to answer.',
                'count' => Quote::query()->where('status', 'pending')->doesntHave('companyQuotations')->count(),
                'url' => route('admin.quote-requests.index', ['status' => 'pending']),
                'tone' => 'blue',
            ],
            [
                'label' => 'Failed background jobs',
                'hint' => 'Emails or pushes that could not be sent. Open to see why and retry.',
                'count' => DB::table('failed_jobs')->count(),
                'url' => route('admin.queue.index'),
                'tone' => 'red',
            ],
            [
                'label' => 'Jobs stuck in the queue',
                'hint' => 'Waiting over ' . self::STUCK_JOB_MINUTES . ' minutes: the queue worker may not be running.',
                'count' => DB::table('jobs')->whereNull('reserved_at')
                    ->where('available_at', '<', now()->subMinutes(self::STUCK_JOB_MINUTES)->getTimestamp())->count(),
                'url' => route('admin.queue.index'),
                'tone' => 'red',
            ],
            [
                'label' => 'Projects idle for ' . ReportPeriod::STALLED_DAYS . '+ days',
                'hint' => 'No progress update from the company.',
                'count' => $this->idleProjectsQuery()->count(),
                'url' => route('admin.reports.index') . '#stalled-projects',
                'tone' => 'red',
            ],
        ];

        return [
            'attention' => $attention,
            'attentionTotal' => array_sum(array_column($attention, 'count')),
            'today' => [
                ['label' => 'New requests', 'count' => Quote::query()->where('created_at', '>=', $today)->count()],
                ['label' => 'New customers', 'count' => Customer::query()->where('created_at', '>=', $today)->count()],
                ['label' => 'New companies', 'count' => SolarCompany::query()->where('created_at', '>=', $today)->count()],
            ],
        ];
    }

    /** Open projects whose last update (or the project itself) is older than the stalled limit. */
    private function idleProjectsQuery()
    {
        $lastUpdate = DB::table('tbl_project_updates')
            ->whereNull('deleted_at')
            ->selectRaw('project_id, MAX(created_at) as last_update_at')
            ->groupBy('project_id');

        return DB::table('tbl_projects as p')
            ->leftJoinSub($lastUpdate, 'u', 'u.project_id', '=', 'p.id')
            ->whereNull('p.deleted_at')
            ->whereIn('p.status', ['accepted', 'in_progress'])
            ->whereRaw('COALESCE(u.last_update_at, p.updated_at) < ?', [now()->subDays(ReportPeriod::STALLED_DAYS)]);
    }

    //Dashboard End

    //Reports Start

    public const REPORT_PRESETS = ReportPeriod::PRESETS;

    public const REPORT_STALLED_DAYS = ReportPeriod::STALLED_DAYS;

    /**
     * Everything on the Reports page for one date range.
     * "Period" figures use records created in the range; "current" figures are the state right now.
     */
    public function getReportsData(array $filters): array
    {
        $period = $this->resolveReportPeriod($filters);
        $from = $period['from'];
        $to = $period['to'];

        return [
            'period' => $period,
            'kpis' => $this->reportKpis($period),
            'trend' => $this->reportTrend($from, $to, $period['days']),
            'quotes' => $this->reportQuotes($from, $to),
            'offers' => $this->reportOffers($from, $to),
            'companyPerformance' => $this->reportCompanyPerformance($from, $to),
            'projects' => $this->reportProjects($from, $to),
            'customers' => $this->reportCustomers($from, $to),
            'companies' => $this->reportCompanies($from, $to),
            'catalog' => $this->reportCatalog(),
            'notifications' => $this->reportNotifications($from, $to),
            'advertising' => BusinessStats::advertising($from, $to),
            'packageOffers' => BusinessStats::packageOffers($from, $to),
            'ratings' => BusinessStats::ratings($from, $to),
            'complaints' => BusinessStats::complaints($from, $to),
        ];
    }

    /**
     * Rows for a CSV download of one report section.
     */
    public function getReportExport(string $section, array $filters): array
    {
        $period = $this->resolveReportPeriod($filters);
        $from = $period['from'];
        $to = $period['to'];
        $suffix = $from->format('Y-m-d') . '_to_' . $to->format('Y-m-d');

        if ($section === 'package_offers') {
            return [
                'filename' => "package-offers_{$suffix}.csv",
                'headers' => ['Offer', 'Title', 'Company', 'Sent by', 'Max load (kW)', 'Price', 'Currency', 'Answer', 'Answered at', 'Customer', 'City', 'Request', 'Project', 'Project status'],
                'rows' => BusinessStats::packageOfferAnswers($from, $to)->map(fn($r) => [
                    $r->offer_id, $r->title_en, $r->company, $r->created_by_type, $r->max_load_kw, $r->price, $r->currency,
                    $r->status, $r->responded_at, $r->full_name ?: $r->username, $r->city,
                    $r->quote_id ? '#Q-' . str_pad((string) $r->quote_id, 5, '0', STR_PAD_LEFT) : '', $r->project_id, $r->project_status,
                ])->all(),
            ];
        }

        if ($section === 'companies') {
            return [
                'filename' => "company-performance_{$suffix}.csv",
                'headers' => ['Company', 'City', 'Status', 'Verified', 'Offers', 'Selected', 'Not selected', 'Withdrawn', 'Win rate %', 'Avg offer (SDG)', 'Avg response (hours)', 'Customers', 'Active projects', 'Completed projects', 'Avg progress %', 'Products'],
                'rows' => array_map(fn($c) => [
                    $c['name'], $c['city'], $c['status'], $c['is_verified'] ? 'Yes' : 'No', $c['offers'], $c['selected'],
                    $c['not_selected'], $c['withdrawn'], $c['win_rate'] ?? '', $c['avg_price_sdg'] ?? '',
                    $c['avg_response_hours'] ?? '', $c['customers'], $c['active_projects'], $c['completed_projects'],
                    $c['avg_progress'] ?? '', $c['products'],
                ], $this->reportCompanyPerformance($from, $to)),
            ];
        }

        if ($section === 'quote_requests') {
            $offers = DB::table('tbl_company_quotations')
                ->whereNull('deleted_at')
                ->selectRaw('quote_id, COUNT(*) as offers')
                ->groupBy('quote_id');

            $rows = DB::table('tbl_quote_requests as q')
                ->leftJoin('tbl_customers as c', 'c.id', '=', 'q.customer_id')
                ->leftJoinSub($offers, 'o', 'o.quote_id', '=', 'q.id')
                ->leftJoin('tbl_company_quotations as s', function ($join) {
                    $join->on('s.quote_id', '=', 'q.id')->where('s.status', 'selected')->whereNull('s.deleted_at');
                })
                ->leftJoin('tbl_solar_companies as sc', 'sc.id', '=', 's.company_id')
                ->whereNull('q.deleted_at')
                ->whereBetween('q.created_at', [$from, $to])
                ->orderBy('q.created_at')
                ->get([
                    'q.id', 'q.created_at', 'c.full_name', 'c.username', 'c.city', 'q.quote_name', 'q.status',
                    'o.offers', 'sc.name as selected_company', 's.price as selected_price', 's.currency as selected_currency',
                ]);

            return [
                'filename' => "quote-requests_{$suffix}.csv",
                'headers' => ['Request', 'Received', 'Customer', 'City', 'Quote name', 'Status', 'Offers', 'Selected company', 'Selected price', 'Currency'],
                'rows' => $rows->map(fn($r) => [
                    '#Q-' . str_pad((string) $r->id, 5, '0', STR_PAD_LEFT), $r->created_at,
                    $r->full_name ?: $r->username, $r->city, $r->quote_name, $r->status, (int) $r->offers,
                    $r->selected_company, $r->selected_price, $r->selected_currency,
                ])->all(),
            ];
        }

        // New customers in the period (no contact details in exports).
        $requests = DB::table('tbl_quote_requests')
            ->whereNull('deleted_at')
            ->selectRaw('customer_id, COUNT(*) as requests')
            ->groupBy('customer_id');

        $rows = DB::table('tbl_customers as c')
            ->leftJoinSub($requests, 'r', 'r.customer_id', '=', 'c.id')
            ->whereNull('c.deleted_at')
            ->whereBetween('c.created_at', [$from, $to])
            ->orderBy('c.created_at')
            ->get(['c.id', 'c.full_name', 'c.username', 'c.city', 'c.gender', 'c.status', 'c.is_active', 'c.created_at', 'r.requests']);

        return [
            'filename' => "new-customers_{$suffix}.csv",
            'headers' => ['ID', 'Name', 'Username', 'City', 'Gender', 'Status', 'Active', 'Joined', 'Quote requests'],
            'rows' => $rows->map(fn($r) => [
                $r->id, $r->full_name, $r->username, $r->city, $r->gender, $r->status,
                $r->is_active ? 'Yes' : 'No', $r->created_at, (int) $r->requests,
            ])->all(),
        ];
    }

    private function resolveReportPeriod(array $filters): array
    {
        return ReportPeriod::resolve($filters, fn() => $this->reportFirstRecordDate());
    }

    private function reportFirstRecordDate(): Carbon
    {
        $dates = array_filter([
            DB::table('tbl_solar_companies')->min('created_at'),
            DB::table('tbl_customers')->min('created_at'),
            DB::table('tbl_quote_requests')->min('created_at'),
        ]);

        return $dates ? Carbon::parse(min($dates))->startOfDay() : now()->startOfYear();
    }

    private function reportCount(string $table, string $column, $from, $to, ?callable $scope = null): int
    {
        $query = DB::table($table)->whereNull('deleted_at')->whereBetween($column, [$from, $to]);

        if ($scope) {
            $scope($query);
        }

        return $query->count();
    }

    private function reportKpis(array $period): array
    {
        $definitions = [
            'quote_requests' => ['Quote requests', 'tbl_quote_requests', 'created_at', null],
            'offers' => ['Offers submitted', 'tbl_company_quotations', 'created_at', null],
            'offers_selected' => ['Offers selected', 'tbl_company_quotations', 'created_at', fn($q) => $q->where('status', 'selected')],
            'projects_started' => ['Projects started', 'tbl_projects', 'created_at', null],
            'projects_completed' => ['Projects completed', 'tbl_projects', 'completed_at', null],
            'new_customers' => ['New customers', 'tbl_customers', 'created_at', null],
            'new_companies' => ['New companies', 'tbl_solar_companies', 'created_at', null],
            'notifications_sent' => ['Notifications sent', 'tbl_notifications', 'published_at', fn($q) => $q->where('status', 'published')],
        ];

        $kpis = [];

        foreach ($definitions as $key => [$label, $table, $column, $scope]) {
            $current = $this->reportCount($table, $column, $period['from'], $period['to'], $scope);
            $previous = $period['previous_from']
                ? $this->reportCount($table, $column, $period['previous_from'], $period['previous_to'], $scope)
                : null;

            $kpis[$key] = [
                'label' => $label,
                'value' => $current,
                'previous' => $previous,
                'change' => ($previous !== null && $previous > 0)
                    ? (int) round(($current - $previous) / $previous * 100)
                    : null,
            ];
        }

        // Share of the period's requests that ended with an accepted offer.
        $requests = $kpis['quote_requests']['value'];
        $won = $this->reportCount('tbl_quote_requests', 'created_at', $period['from'], $period['to'],
            fn($q) => $q->whereIn('status', ['accepted', 'completed']));

        $kpis['conversion'] = [
            'label' => 'Request conversion',
            'value' => $requests > 0 ? (int) round($won / $requests * 100) : 0,
            'suffix' => '%',
            'previous' => null,
            'change' => null,
            'hint' => "{$won} of {$requests} requests accepted an offer",
        ];

        return $kpis;
    }

    private function reportTrend(Carbon $from, Carbon $to, int $days): array
    {
        // Daily buckets for up to ~2 months, monthly beyond that.
        $monthly = $days > 62;
        $format = $monthly ? '%Y-%m' : '%Y-%m-%d';

        $series = [
            'requests' => 'tbl_quote_requests',
            'offers' => 'tbl_company_quotations',
            'customers' => 'tbl_customers',
            'companies' => 'tbl_solar_companies',
        ];

        $counts = [];

        foreach ($series as $key => $table) {
            $counts[$key] = DB::table($table)
                ->whereNull('deleted_at')
                ->whereBetween('created_at', [$from, $to])
                ->selectRaw("DATE_FORMAT(created_at, '{$format}') as bucket, COUNT(*) as total")
                ->groupBy('bucket')
                ->pluck('total', 'bucket');
        }

        $buckets = [];
        $cursor = $monthly ? $from->copy()->startOfMonth() : $from->copy()->startOfDay();

        while ($cursor->lessThanOrEqualTo($to)) {
            $key = $monthly ? $cursor->format('Y-m') : $cursor->format('Y-m-d');

            $buckets[] = [
                'label' => $monthly ? $cursor->format('M Y') : $cursor->format('d M'),
                'short' => $monthly ? $cursor->format('M') : $cursor->format('d'),
                'requests' => (int) ($counts['requests'][$key] ?? 0),
                'offers' => (int) ($counts['offers'][$key] ?? 0),
                'customers' => (int) ($counts['customers'][$key] ?? 0),
                'companies' => (int) ($counts['companies'][$key] ?? 0),
            ];

            $monthly ? $cursor->addMonth() : $cursor->addDay();
        }

        return [
            'monthly' => $monthly,
            'buckets' => $buckets,
            'max' => max(1, collect($buckets)->max(fn($b) => max($b['requests'], $b['offers']))),
        ];
    }

    private function reportQuotes(Carbon $from, Carbon $to): array
    {
        $base = fn() => DB::table('tbl_quote_requests as q')
            ->whereNull('q.deleted_at')
            ->whereBetween('q.created_at', [$from, $to]);

        $offerSummary = DB::table('tbl_company_quotations')
            ->whereNull('deleted_at')
            ->selectRaw('quote_id, COUNT(*) as offers, MIN(created_at) as first_offer_at')
            ->groupBy('quote_id');

        $coverage = $base()
            ->leftJoinSub($offerSummary, 'o', 'o.quote_id', '=', 'q.id')
            ->selectRaw('COUNT(*) as total')
            ->selectRaw('SUM(CASE WHEN o.offers > 0 THEN 1 ELSE 0 END) as with_offers')
            ->selectRaw('AVG(COALESCE(o.offers, 0)) as avg_offers')
            ->selectRaw('AVG(TIMESTAMPDIFF(MINUTE, q.created_at, o.first_offer_at)) as avg_minutes_to_first_offer')
            ->first();

        $total = (int) $coverage->total;

        // Current backlog: pending requests that no company has answered yet (any date).
        $backlogQuery = DB::table('tbl_quote_requests as q')
            ->leftJoin('tbl_customers as c', 'c.id', '=', 'q.customer_id')
            ->whereNull('q.deleted_at')
            ->where('q.status', 'pending')
            ->whereNotExists(function ($sub) {
                $sub->from('tbl_company_quotations as o')
                    ->whereColumn('o.quote_id', 'q.id')
                    ->whereNull('o.deleted_at');
            });

        return [
            'total' => $total,
            'by_status' => $base()->selectRaw('q.status as k, COUNT(*) as n')->groupBy('k')->orderByDesc('n')->pluck('n', 'k')->all(),
            'by_service' => $base()
                ->selectRaw("COALESCE(NULLIF(TRIM(q.quote_name), ''), 'Not specified') as k, COUNT(*) as n")
                ->groupBy('k')->orderByDesc('n')->limit(8)->pluck('n', 'k')->all(),
            'by_city' => $base()
                ->leftJoin('tbl_customers as c', 'c.id', '=', 'q.customer_id')
                ->selectRaw("COALESCE(NULLIF(TRIM(c.city), ''), 'Unknown') as k, COUNT(*) as n")
                ->groupBy('k')->orderByDesc('n')->limit(8)->pluck('n', 'k')->all(),
            'with_offers' => (int) $coverage->with_offers,
            'with_offers_rate' => $total > 0 ? (int) round($coverage->with_offers / $total * 100) : 0,
            'avg_offers' => round((float) $coverage->avg_offers, 1),
            'avg_hours_to_first_offer' => $coverage->avg_minutes_to_first_offer !== null
                ? round($coverage->avg_minutes_to_first_offer / 60, 1)
                : null,
            'backlog_count' => (clone $backlogQuery)->count(),
            'backlog' => $backlogQuery
                ->orderBy('q.created_at')
                ->limit(10)
                ->get(['q.id', 'q.created_at', 'q.quote_name', 'c.full_name', 'c.username', 'c.city'])
                ->map(fn($r) => [
                    'id' => $r->id,
                    'customer' => $r->full_name ?: ($r->username ?: '—'),
                    'city' => $r->city ?: '—',
                    'service' => $r->quote_name ?: '—',
                    'created_at' => Carbon::parse($r->created_at),
                    'age_hours' => (int) Carbon::parse($r->created_at)->diffInHours(now()),
                ])->all(),
        ];
    }

    private function reportOffers(Carbon $from, Carbon $to): array
    {
        $base = fn() => DB::table('tbl_company_quotations')
            ->whereNull('deleted_at')
            ->whereBetween('created_at', [$from, $to]);

        $byStatus = $base()->selectRaw('status as k, COUNT(*) as n')->groupBy('k')->orderByDesc('n')->pluck('n', 'k')->all();

        $selected = (int) ($byStatus['selected'] ?? 0);
        $decided = $selected + (int) ($byStatus['not_selected'] ?? 0);

        return [
            'total' => array_sum($byStatus),
            'by_status' => $byStatus,
            'win_rate' => $decided > 0 ? (int) round($selected / $decided * 100) : null,
            'prices' => $base()
                ->selectRaw('currency, COUNT(*) as n, AVG(price) as avg_price, MIN(price) as min_price, MAX(price) as max_price')
                ->selectRaw("AVG(CASE WHEN status = 'selected' THEN price END) as avg_selected_price")
                ->selectRaw("SUM(CASE WHEN status = 'selected' THEN price ELSE 0 END) as selected_value")
                ->groupBy('currency')
                ->orderByDesc('n')
                ->get()
                ->map(fn($r) => [
                    'currency' => $r->currency,
                    'count' => (int) $r->n,
                    'avg' => (float) $r->avg_price,
                    'min' => (float) $r->min_price,
                    'max' => (float) $r->max_price,
                    'avg_selected' => $r->avg_selected_price !== null ? (float) $r->avg_selected_price : null,
                    'selected_value' => (float) $r->selected_value,
                ])->all(),
        ];
    }

    private function reportCompanyPerformance(Carbon $from, Carbon $to): array
    {
        $offers = DB::table('tbl_company_quotations as o')
            ->join('tbl_quote_requests as q', 'q.id', '=', 'o.quote_id')
            ->whereNull('o.deleted_at')
            ->whereBetween('o.created_at', [$from, $to])
            ->selectRaw('o.company_id, COUNT(*) as offers')
            ->selectRaw("SUM(o.status = 'selected') as selected")
            ->selectRaw("SUM(o.status = 'not_selected') as not_selected")
            ->selectRaw("SUM(o.status = 'withdrawn') as withdrawn")
            ->selectRaw("AVG(CASE WHEN o.currency = 'SDG' THEN o.price END) as avg_price_sdg")
            ->selectRaw('AVG(TIMESTAMPDIFF(MINUTE, q.created_at, o.created_at)) as avg_response_minutes')
            ->groupBy('o.company_id');

        $projects = DB::table('tbl_projects')
            ->whereNull('deleted_at')
            ->selectRaw('company_id')
            // A company's customers: everyone who accepted one of its offers (= has a project with it).
            ->selectRaw('COUNT(DISTINCT customer_id) as customers')
            ->selectRaw("SUM(status IN ('accepted', 'in_progress', 'handover_pending')) as active_projects")
            ->selectRaw("SUM(status = 'completed') as completed_projects")
            ->selectRaw("AVG(CASE WHEN status IN ('accepted', 'in_progress', 'handover_pending') THEN progress_percent END) as avg_progress")
            ->groupBy('company_id');

        $products = DB::table('tbl_products')
            ->whereNull('deleted_at')
            ->selectRaw('company_id, COUNT(*) as products')
            ->groupBy('company_id');

        return DB::table('tbl_solar_companies as sc')
            ->leftJoinSub($offers, 'o', 'o.company_id', '=', 'sc.id')
            ->leftJoinSub($projects, 'p', 'p.company_id', '=', 'sc.id')
            ->leftJoinSub($products, 'pr', 'pr.company_id', '=', 'sc.id')
            ->whereNull('sc.deleted_at')
            ->get([
                'sc.id', 'sc.name', 'sc.city', 'sc.status', 'sc.is_verified', 'sc.is_active',
                'o.offers', 'o.selected', 'o.not_selected', 'o.withdrawn', 'o.avg_price_sdg', 'o.avg_response_minutes',
                'p.customers', 'p.active_projects', 'p.completed_projects', 'p.avg_progress', 'pr.products',
            ])
            ->map(function ($r) {
                $selected = (int) $r->selected;
                $decided = $selected + (int) $r->not_selected;

                return [
                    'id' => $r->id,
                    'name' => $r->name,
                    'city' => $r->city ?: '—',
                    'status' => $r->status,
                    'is_verified' => (bool) $r->is_verified,
                    'is_active' => (bool) $r->is_active,
                    'offers' => (int) $r->offers,
                    'selected' => $selected,
                    'not_selected' => (int) $r->not_selected,
                    'withdrawn' => (int) $r->withdrawn,
                    'win_rate' => $decided > 0 ? (int) round($selected / $decided * 100) : null,
                    'avg_price_sdg' => $r->avg_price_sdg !== null ? round((float) $r->avg_price_sdg, 2) : null,
                    'avg_response_hours' => $r->avg_response_minutes !== null ? round($r->avg_response_minutes / 60, 1) : null,
                    'customers' => (int) $r->customers,
                    'active_projects' => (int) $r->active_projects,
                    'completed_projects' => (int) $r->completed_projects,
                    'avg_progress' => $r->avg_progress !== null ? (int) round($r->avg_progress) : null,
                    'products' => (int) $r->products,
                ];
            })
            ->sortBy([
                ['selected', 'desc'],
                ['offers', 'desc'],
                ['name', 'asc'],
            ])
            ->values()
            ->all();
    }

    private function reportProjects(Carbon $from, Carbon $to): array
    {
        $current = DB::table('tbl_projects')->whereNull('deleted_at');

        $completedInPeriod = DB::table('tbl_projects')
            ->whereNull('deleted_at')
            ->whereNotNull('completed_at')
            ->whereBetween('completed_at', [$from, $to]);

        $avgCompletionHours = (clone $completedInPeriod)
            ->selectRaw('AVG(TIMESTAMPDIFF(HOUR, COALESCE(accepted_at, created_at), completed_at)) as hours')
            ->value('hours');

        $lastUpdate = DB::table('tbl_project_updates')
            ->whereNull('deleted_at')
            ->selectRaw('project_id, MAX(created_at) as last_update_at')
            ->groupBy('project_id');

        $stalledBefore = now()->subDays(self::REPORT_STALLED_DAYS);

        $stalled = DB::table('tbl_projects as p')
            ->leftJoinSub($lastUpdate, 'u', 'u.project_id', '=', 'p.id')
            ->leftJoin('tbl_solar_companies as sc', 'sc.id', '=', 'p.company_id')
            ->leftJoin('tbl_customers as c', 'c.id', '=', 'p.customer_id')
            ->whereNull('p.deleted_at')
            ->whereIn('p.status', ['accepted', 'in_progress'])
            ->whereRaw('COALESCE(u.last_update_at, p.updated_at) < ?', [$stalledBefore])
            ->orderByRaw('COALESCE(u.last_update_at, p.updated_at)')
            ->limit(10)
            ->get(['p.id', 'p.quote_id', 'p.status', 'p.progress_percent', 'sc.name as company', 'c.full_name', 'c.username', DB::raw('COALESCE(u.last_update_at, p.updated_at) as last_activity_at')])
            ->map(fn($r) => [
                'id' => $r->id,
                'quote_id' => $r->quote_id,
                'status' => $r->status,
                'progress' => (int) $r->progress_percent,
                'company' => $r->company ?: '—',
                'customer' => $r->full_name ?: ($r->username ?: '—'),
                'idle_days' => (int) Carbon::parse($r->last_activity_at)->diffInDays(now()),
            ])->all();

        return [
            'by_status' => (clone $current)->selectRaw('status as k, COUNT(*) as n')->groupBy('k')->orderByDesc('n')->pluck('n', 'k')->all(),
            'total' => (clone $current)->count(),
            'started_in_period' => DB::table('tbl_projects')->whereNull('deleted_at')->whereBetween('created_at', [$from, $to])->count(),
            'completed_in_period' => (clone $completedInPeriod)->count(),
            'avg_completion_days' => $avgCompletionHours !== null ? round($avgCompletionHours / 24, 1) : null,
            'avg_active_progress' => (int) round((float) (clone $current)->whereIn('status', Project::ACTIVE_STATUSES)->avg('progress_percent')),
            'milestones' => DB::table('tbl_project_milestones as m')
                ->join('tbl_projects as p', 'p.id', '=', 'm.project_id')
                ->whereNull('m.deleted_at')
                ->whereNull('p.deleted_at')
                ->selectRaw('m.status as k, COUNT(*) as n')
                ->groupBy('k')->orderByDesc('n')->pluck('n', 'k')->all(),
            'updates_in_period' => DB::table('tbl_project_updates')->whereNull('deleted_at')->whereBetween('created_at', [$from, $to])->count(),
            'stalled' => $stalled,
        ];
    }

    private function reportCustomers(Carbon $from, Carbon $to): array
    {
        $all = fn() => DB::table('tbl_customers')->whereNull('deleted_at');
        $total = $all()->count();

        $devices = DB::table('tbl_customer_device_tokens');
        $appUsers = (clone $devices)->distinct()->count('customer_id');

        $requestsInPeriod = DB::table('tbl_quote_requests')
            ->whereNull('deleted_at')
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw("customer_id, COUNT(*) as requests, SUM(status IN ('accepted', 'completed')) as accepted")
            ->groupBy('customer_id');

        $customersWithRequests = (clone $requestsInPeriod)->get()->count();

        return [
            'total' => $total,
            'active' => $all()->where('is_active', true)->count(),
            'new_in_period' => $all()->whereBetween('created_at', [$from, $to])->count(),
            'by_status' => $all()->selectRaw('status as k, COUNT(*) as n')->groupBy('k')->orderByDesc('n')->pluck('n', 'k')->all(),
            'by_city' => $all()->selectRaw("COALESCE(NULLIF(TRIM(city), ''), 'Unknown') as k, COUNT(*) as n")->groupBy('k')->orderByDesc('n')->limit(8)->pluck('n', 'k')->all(),
            'by_gender' => $all()->selectRaw("COALESCE(gender, 'Not set') as k, COUNT(*) as n")->groupBy('k')->orderByDesc('n')->pluck('n', 'k')->all(),
            'without_email' => $all()->where(fn($q) => $q->whereNull('email')->orWhere('email', ''))->count(),
            'app_users' => $appUsers,
            'app_users_rate' => $total > 0 ? (int) round($appUsers / $total * 100) : 0,
            'by_platform' => (clone $devices)->selectRaw("COALESCE(platform, 'Unknown') as k, COUNT(*) as n")->groupBy('k')->orderByDesc('n')->pluck('n', 'k')->all(),
            'by_lang' => (clone $devices)->selectRaw("COALESCE(lang, 'en') as k, COUNT(*) as n")->groupBy('k')->orderByDesc('n')->pluck('n', 'k')->all(),
            'notifications_enabled' => (clone $devices)->where('is_active', true)->distinct()->count('customer_id'),
            'with_requests_in_period' => $customersWithRequests,
            'top_requesters' => DB::table('tbl_customers as c')
                ->joinSub($requestsInPeriod, 'r', 'r.customer_id', '=', 'c.id')
                ->whereNull('c.deleted_at')
                ->orderByDesc('r.requests')
                ->orderBy('c.full_name')
                ->limit(10)
                ->get(['c.id', 'c.full_name', 'c.username', 'c.city', 'r.requests', 'r.accepted'])
                ->map(fn($r) => [
                    'id' => $r->id,
                    'name' => $r->full_name ?: $r->username,
                    'city' => $r->city ?: '—',
                    'requests' => (int) $r->requests,
                    'accepted' => (int) $r->accepted,
                ])->all(),
        ];
    }

    private function reportCompanies(Carbon $from, Carbon $to): array
    {
        $all = fn() => DB::table('tbl_solar_companies')->whereNull('deleted_at');

        $withProducts = DB::table('tbl_products')->whereNull('deleted_at')->distinct()->pluck('company_id');

        return [
            'total' => $all()->count(),
            'new_in_period' => $all()->whereBetween('created_at', [$from, $to])->count(),
            'by_status' => $all()->selectRaw('status as k, COUNT(*) as n')->groupBy('k')->orderByDesc('n')->pluck('n', 'k')->all(),
            'verified' => $all()->where('is_verified', true)->count(),
            'active' => $all()->where('is_active', true)->count(),
            'by_city' => $all()->selectRaw("COALESCE(NULLIF(TRIM(city), ''), 'Unknown') as k, COUNT(*) as n")->groupBy('k')->orderByDesc('n')->limit(8)->pluck('n', 'k')->all(),
            'approved_without_products' => $all()->where('status', 'approved')->whereNotIn('id', $withProducts)->count(),
            'in_carousel' => DB::table('tbl_company_carousels')->whereNull('deleted_at')->where('is_active', true)->distinct()->count('company_id'),
        ];
    }

    private function reportCatalog(): array
    {
        $products = fn() => DB::table('tbl_products')->whereNull('tbl_products.deleted_at');

        return [
            'products' => $products()->count(),
            'active_products' => $products()->where('is_active', true)->count(),
            'by_type' => $products()->selectRaw('type as k, COUNT(*) as n')->groupBy('k')->orderByDesc('n')->pluck('n', 'k')->all(),
            'by_supplier' => $products()
                ->join('tbl_suppliers as s', 's.id', '=', 'tbl_products.supplier_id')
                ->whereNull('s.deleted_at')
                ->selectRaw('s.name as k, COUNT(*) as n')
                ->groupBy('k')->orderByDesc('n')->limit(8)->pluck('n', 'k')->all(),
            'suppliers' => DB::table('tbl_suppliers')->whereNull('deleted_at')->count(),
            'active_suppliers' => DB::table('tbl_suppliers')->whereNull('deleted_at')->where('is_active', true)->count(),
            'companies_with_products' => $products()->distinct()->count('company_id'),
        ];
    }

    private function reportNotifications(Carbon $from, Carbon $to): array
    {
        $sent = fn() => DB::table('tbl_notifications')
            ->whereNull('deleted_at')
            ->where('status', 'published')
            ->whereBetween('published_at', [$from, $to]);

        $deliveries = DB::table('tbl_customer_notifications as cn')
            ->joinSub($sent()->select('id'), 'n', 'n.id', '=', 'cn.notification_id')
            ->whereNull('cn.deleted_at')
            ->selectRaw('COUNT(*) as recipients, SUM(cn.read_at IS NOT NULL) as read_count')
            ->first();

        $recipients = (int) $deliveries->recipients;

        return [
            'sent' => $sent()->count(),
            'by_sender' => $sent()->selectRaw('sender_type as k, COUNT(*) as n')->groupBy('k')->orderByDesc('n')->pluck('n', 'k')->all(),
            'by_type' => $sent()->selectRaw('type as k, COUNT(*) as n')->groupBy('k')->orderByDesc('n')->pluck('n', 'k')->all(),
            'recipients' => $recipients,
            'read' => (int) $deliveries->read_count,
            'read_rate' => $recipients > 0 ? (int) round($deliveries->read_count / $recipients * 100) : null,
        ];
    }

    //Reports End

    //Compaines Managment Start

    public function getCompanies()
    {
        return SolarCompany::query()
            ->withAvg(['ratings as visible_rating_avg' => fn($query) => $query->visible()], 'stars')
            ->withCount(['ratings as visible_rating_count' => fn($query) => $query->visible()])
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
            ->latest()
            ->paginate(10);
    }

    public function verifiedCount()
    {
        return SolarCompany::where('is_verified', true)->count();
    }

    public function pendingCount(): int
    {
        return SolarCompany::where('status', 'pending')->count();
    }

    public function inactiveCount()
    {
        return SolarCompany::where('is_active', false)->count();
    }

    public function addNewCompany(array $data): array
    {
        try {
            return DB::transaction(function () use ($data) {
                $baseSlug = Str::slug($data['name']);

                if ($baseSlug === '') {
                    $baseSlug = 'solar-company';
                }

                // Generate a unique slug using the model
                $slug = $baseSlug;
                $counter = 1;

                while (SolarCompany::where('slug', $slug)->exists()) {
                    $slug = $baseSlug . '-' . $counter++;
                }

                // Create the company using Eloquent
                SolarCompany::create([
                    'name' => $data['name'],
                    'slug' => $slug,
                    'username' => $data['username'],
                    'email' => $data['email'] ?? null,
                    'phone' => $data['phone'] ?? null,
                    'city' => $data['city'] ?? null,
                    'license_number' => $data['license_number'] ?? null,
                    'services' => $data['services'],
                    'ar_services' => $data['ar_services'],
                    'description' => $data['description'] ?? null,
                    'ar_description' => $data['ar_description'] ?? null,
                    'password' => Hash::make($data['password']),
                    'status' => $data['status'],
                    'is_verified' => (int) $data['is_verified'],
                    'is_active' => (int) $data['is_active'],
                    'year_of_exp' => (int) $data['year_of_exp'],
                    'number_of_projects' => (int) $data['number_of_projects'],
                    'commission_rate' => round((float) ($data['commission_rate'] ?? 0), 2),
                    'show_email_in_app' => (bool) ($data['show_email_in_app'] ?? true),
                    'show_phone_in_app' => (bool) ($data['show_phone_in_app'] ?? true),
                    'show_quote_in_app' => (bool) ($data['show_quote_in_app'] ?? true),
                ]);

                return [
                    'success' => true,
                    'message' => 'Company created successfully.',
                ];
            });
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'message' => 'Unable to create the company. Please check the submitted information and try again.',
            ];
        }
    }
    public function getCompanyById(int $id): array
    {
        $company = SolarCompany::find($id);

        if (!$company) {
            return [
                'success' => false,
                'message' => 'Company not found.',
            ];
        }

        return [
            'success' => true,
            'company' => $company,
        ];
    }

    /**
     * SunXFinder commission from this company's accepted offers, one row per currency:
     * currency, accepted (count), offer_value and commission.
     */
    public function getCompanyCommissionSummary(int $companyId): \Illuminate\Support\Collection
    {
        return CompanyQuotation::query()
            ->where('company_id', $companyId)
            ->where('status', 'selected')
            ->selectRaw('currency, COUNT(*) as accepted, SUM(price) as offer_value, SUM(commission_amount) as commission')
            ->groupBy('currency')
            ->orderBy('currency')
            ->get();
    }

    public function updateCompany(int $id, array $data): array
    {
        try {
            return DB::transaction(function () use ($id, $data) {
                $company = SolarCompany::find($id);

                if (!$company) {
                    return [
                        'success' => false,
                        'message' => 'Company not found.',
                    ];
                }

                // Validate unique fields in the repository.
                $validator = Validator::make($data, [
                    'username' => [
                        'required',
                        'string',
                        'max:191',
                        Rule::unique('tbl_solar_companies', 'username')
                            ->ignore($company->id),
                    ],
                    'email' => [
                        'nullable',
                        'email',
                        'max:191',
                        Rule::unique('tbl_solar_companies', 'email')
                            ->ignore($company->id),
                    ],
                    'slug' => [
                        'sometimes',
                        'required',
                        Rule::unique('tbl_solar_companies', 'slug')
                            ->ignore($company->id),
                    ],
                ], [
                    'slug.unique' => 'Another company already uses this profile link (slug).',
                ]);

                if ($validator->fails()) {
                    return [
                        'success' => false,
                        'message' => $validator->errors()->first(),
                    ];
                }

                $company->name = $data['name'];
                $company->username = $data['username'];
                if (!empty($data['slug'])) {
                    $company->slug = $data['slug'];
                }
                $company->email = $data['email'] ?? null;
                $company->phone = $data['phone'] ?? null;
                $company->city = $data['city'] ?? null;
                $company->license_number = $data['license_number'] ?? null;
                $company->services = $data['services'] ?? null;
                $company->ar_services = $data['ar_services'] ?? null;
                $company->description = $data['description'] ?? null;
                $company->ar_description = $data['ar_description'] ?? null;
                $company->status = $data['status'];
                $company->is_verified = (int) $data['is_verified'];
                $company->is_active = (int) $data['is_active'];
                $company->year_of_exp = $data['year_of_exp'] ?? null;
                $company->number_of_projects = $data['number_of_projects'] ?? null;
                // Offers already sent keep the rate they were sent with.
                $company->commission_rate = round((float) ($data['commission_rate'] ?? 0), 2);

                // Contact details in the app (unchanged when the form does not send them).
                if (array_key_exists('show_email_in_app', $data)) {
                    $company->show_email_in_app = (bool) $data['show_email_in_app'];
                }
                if (array_key_exists('show_phone_in_app', $data)) {
                    $company->show_phone_in_app = (bool) $data['show_phone_in_app'];
                }
                if (array_key_exists('show_quote_in_app', $data)) {
                    $company->show_quote_in_app = (bool) $data['show_quote_in_app'];
                }

                // Only change the password when a new one is supplied.
                if (!empty($data['password'])) {
                    $company->password = Hash::make($data['password']);
                }

                $company->save();

                return [
                    'success' => true,
                    'message' => 'Company updated successfully.',
                ];
            });
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'message' => 'Unable to update the company. Please try again.',
            ];
        }
    }
    /** The password a company gets when the admin resets it: "{username}@SUNX09*#". */
    public static function defaultCompanyPassword(SolarCompany $company): string
    {
        return trim((string) $company->username) . '@SUNX09*#';
    }

    /**
     * Reset a company's password to the default (when the company forgot it).
     * Also signs the company out of devices where it chose "remember me".
     */
    public function resetCompanyPassword(int $id): array
    {
        $company = SolarCompany::find($id);

        if (!$company) {
            return ['success' => false, 'message' => 'Company not found.'];
        }

        if (trim((string) $company->username) === '') {
            return ['success' => false, 'message' => "{$company->name} has no username. Set one in Update company first."];
        }

        try {
            $password = self::defaultCompanyPassword($company);

            $company->forceFill([
                'password' => Hash::make($password),
                'remember_token' => Str::random(60),
            ])->save();

            ActivityLogger::log(
                'password_reset',
                "Admin reset the password of company {$company->name} to the default",
                $company,
                ['company_id' => $company->id],
                ActivityLogger::actorFor(auth()->guard('admin')->user()),
                'auth'
            );

            return [
                'success' => true,
                'message' => "Password of {$company->name} reset. Username: {$company->username} | New password: {$password}",
            ];
        } catch (Throwable $e) {
            report($e);

            return ['success' => false, 'message' => 'Unable to reset the password. Please try again.'];
        }
    }

    public function deleteCompany(int $id): array
    {
        try {
            $company = SolarCompany::find($id);

            if (!$company) {
                return [
                    'success' => false,
                    'message' => 'Company not found.',
                ];
            }

            app(Helper::class)->archiveItem($company, 'company', null, 'website');

            // Keep the status in step with the soft delete.
            $company->forceFill(['status' => 'deleted'])->save();
            $company->delete();

            return [
                'success' => true,
                'message' => 'Company deleted successfully.',
            ];
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'message' => 'Unable to delete the company. Please try again.',
            ];
        }
    }

    //Compaines Managment END

    //Customer Managment START

    public function createCustomer(array $data): array
    {
        try {
            $customer = new Customer();

            $customer->username = $data['username'];
            $customer->full_name = $data['full_name'];
            $customer->phone = $data['phone'] ?? null;
            // Optional: store NULL (not "") so the unique email index allows many blanks.
            $customer->email = ($data['email'] ?? null) ?: null;
            $customer->gender = $data['gender'];
            $customer->city = $data['city'] ?? null;
            $customer->address = $data['address'] ?? null;
            $customer->status = $data['status'];
            $customer->registration_source = 'admin';
            $customer->preferred_language = 'en';

            // Only active customers can have active accounts.
            $customer->is_active = $data['status'] === 'active' ? 1 : 0;

            // The Customer model's hashed cast hashes this password.
            $customer->password = $data['password'];

            if (!$customer->save()) {
                return [
                    'success' => false,
                    'message' => 'Unable to create the customer.',
                ];
            }

            return [
                'success' => true,
                'message' => 'Customer created successfully.',
                'customer' => $customer,
            ];
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'message' => 'Unable to create the customer. Please try again.',
            ];
        }
    }

    public function getCustomers(int $perPage = 10, ?string $status = null)
    {
        // The last company the customer dealt with = the company of their latest project
        // (a project is created when the customer accepts that company's offer).
        $lastProject = fn(string $column) => DB::table('tbl_projects as lp')
            ->join('tbl_solar_companies as lc', 'lc.id', '=', 'lp.company_id')
            ->whereColumn('lp.customer_id', 'tbl_customers.id')
            ->whereNull('lp.deleted_at')
            ->orderByDesc('lp.created_at')
            ->orderByDesc('lp.id')
            ->limit(1)
            ->select($column);

        return Customer::query()
            ->select('tbl_customers.*')
            ->selectSub($lastProject('lc.id'), 'last_company_id')
            ->selectSub($lastProject('lc.name'), 'last_company_name')
            ->selectSub($lastProject('lp.created_at'), 'last_company_at')
            // tokens_count > 0 means the customer is signed in on the app.
            ->withCount('tokens')
            // e.g. ?status=pending from the "Customers waiting for approval" alert.
            ->when($status, fn($query) => $query->where('status', $status))
            ->orderByDesc('created_at')
            ->latest()
            ->paginate($perPage)
            ->withQueryString();
    }

    /** Customers with at least one valid app token (signed in on a device). */
    public function signedInCustomerCount(): int
    {
        return Customer::query()->has('tokens')->count();
    }

    /**
     * Signs a customer out of the app: revokes the API tokens (the next request gets 401)
     * and stops push notifications to their devices until they sign in again.
     */
    public function signOutCustomer(int $id): array
    {
        $customer = Customer::query()->find($id);

        if (!$customer) {
            return ['success' => false, 'message' => 'Customer not found.'];
        }

        $revoked = $this->revokeCustomerSessions($customer->id);
        $name = $customer->full_name ?: $customer->username;

        return [
            'success' => true,
            'message' => $revoked
                ? "{$name} was signed out of the app."
                : "{$name} was not signed in on any device.",
        ];
    }

    /** The password a customer gets when the admin resets it: "{username}@SUNX09*#". */
    public static function defaultCustomerPassword(Customer $customer): string
    {
        return trim((string) $customer->username) . '@SUNX09*#';
    }

    /**
     * Reset a customer's password to the default (when the customer forgot it).
     * Also signs the customer out of the app on every device.
     */
    public function resetCustomerPassword(int $id): array
    {
        $customer = Customer::query()->find($id);

        if (!$customer) {
            return ['success' => false, 'message' => 'Customer not found.'];
        }

        $name = $customer->full_name ?: $customer->username;

        if (trim((string) $customer->username) === '') {
            return ['success' => false, 'message' => "{$name} has no username. Set one in Edit customer first."];
        }

        try {
            $password = self::defaultCustomerPassword($customer);

            $customer->forceFill(['password' => Hash::make($password)])->save();

            $this->revokeCustomerSessions($customer->id);

            ActivityLogger::log(
                'password_reset',
                "Admin reset the password of customer {$name} to the default",
                $customer,
                ['customer_id' => $customer->id],
                ActivityLogger::actorFor(auth()->guard('admin')->user()),
                'auth'
            );

            return [
                'success' => true,
                'message' => "Password of {$name} reset. Username: {$customer->username} | New password: {$password}",
            ];
        } catch (Throwable $e) {
            report($e);

            return ['success' => false, 'message' => 'Unable to reset the password. Please try again.'];
        }
    }

    /** Signs every customer out of the app. They must log in again. */
    public function forceLogoutAllCustomers(): array
    {
        try {
            $customers = $this->revokeAllCustomerSessions();
        } catch (Throwable $e) {
            report($e);

            return ['success' => false, 'message' => 'Unable to sign customers out. Please try again.'];
        }

        return [
            'success' => true,
            'message' => $customers
                ? "{$customers} customer" . ($customers === 1 ? ' was' : 's were') . ' signed out of the app.'
                : 'No customers were signed in.',
        ];
    }

    /** Deletes every customer API token and turns off all device push tokens. Returns customers signed out. */
    private function revokeAllCustomerSessions(): int
    {
        $customers = Customer::query()->has('tokens')->count();

        DB::table('personal_access_tokens')
            ->where('tokenable_type', Customer::class)
            ->delete();

        CustomerDeviceToken::query()->update(['is_active' => false]);

        return $customers;
    }

    /** Deletes the customer's API tokens and turns off their device push tokens. Returns tokens removed. */
    private function revokeCustomerSessions(int $customerId): int
    {
        $revoked = DB::table('personal_access_tokens')
            ->where('tokenable_type', Customer::class)
            ->where('tokenable_id', $customerId)
            ->delete();

        CustomerDeviceToken::query()->where('customer_id', $customerId)->update(['is_active' => false]);

        return $revoked;
    }

    public function customerAccountCount(): int
    {
        return Customer::count();
    }

    public function activeCustomerAccountCount(): int
    {
        return Customer::where('status', 'active')
            ->where('is_active', true)
            ->count();
    }

    public function pendingCustomerAccountCount(): int
    {
        return Customer::where('status', 'pending')->count();
    }

    public function inactiveCustomerAccountCount(): int
    {
        return Customer::where('is_active', false)->count();
    }

    public function getCustomerById(int $id): array
    {
        try {
            $customer = Customer::query()
                // For the "App access" panel on the edit page.
                ->withCount([
                    'tokens',
                    'deviceTokens as active_devices_count' => fn($q) => $q->where('is_active', true),
                ])
                ->find($id);

            if (!$customer) {
                return [
                    'success' => false,
                    'message' => 'Customer not found.',
                ];
            }

            return [
                'success' => true,
                'customer' => $customer,
            ];
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'message' => 'Unable to retrieve the customer.',
            ];
        }
    }

    public function updateCustomer(int $id, array $data): array
    {

        try {
            $customer = Customer::find($id);

            if (!$customer) {
                return [
                    'success' => false,
                    'message' => 'Customer not found.',
                ];
            }

            $previousStatus = $customer->status;
            $wasActive = $previousStatus === 'active';

            $customer->username = $data['username'];
            $customer->full_name = $data['full_name'];
            $customer->phone = $data['phone'] ?? null;
            // Optional: store NULL (not "") so the unique email index allows many blanks.
            $customer->email = ($data['email'] ?? null) ?: null;
            $customer->gender = $data['gender'];
            $customer->city = $data['city'] ?? null;
            $customer->address = $data['address'] ?? null;
            $customer->status = $data['status'];

            // Set is_active automatically based on customer status.
            $customer->is_active = ($data['status'] === 'active') ? 1 : 0;

            // Update password only when a new password is provided.
            if (!empty($data['password'])) {
                $customer->password = $data['password'];
            }

            if (!$customer->save()) {
                return [
                    'success' => false,
                    'message' => 'Unable to update the customer.',
                ];
            }

            if ($customer->status === 'suspended') {
                // Revoke every app login immediately and stop push delivery.
                $customer->tokens()->delete();
                CustomerDeviceToken::query()
                    ->where('customer_id', $customer->id)
                    ->update(['is_active' => false]);
            }

            // Account approved (pending/suspended -> active): tell the customer.
            if (!$wasActive && $customer->status === 'active') {
                app(Helper::class)->notifyCustomerAccountApproved((int) $customer->id);
            }

            if (
                $previousStatus === 'pending'
                && $customer->registration_source === 'website'
                && in_array($customer->status, ['active', 'suspended'], true)
                && filter_var($customer->email, FILTER_VALIDATE_EMAIL)
            ) {
                try {
                    SendCustomerAccountStatusEmail::dispatch(
                        (int) $customer->id,
                        $customer->status === 'active' ? 'approved' : 'declined'
                    );
                } catch (Throwable $emailQueueException) {
                    // The status update is already saved; a mail queue problem must not undo it.
                    report($emailQueueException);
                }
            }

            return [
                'success' => true,
                'message' => 'Customer updated successfully.',
                'customer' => $customer,
            ];
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'message' => 'Unable to update the customer. Please try again.',
            ];
        }
    }

    /**
     * Stop or re-allow the mobile app for one customer. The app reads app_status and
     * the message (in its language) from /main-data. Optionally pushes the message.
     */
    public function setCustomerAppStatus(int $id, string $status, ?string $messageEn, ?string $messageAr, bool $push): array
    {
        try {
            $customer = Customer::find($id);

            if (!$customer) {
                return ['success' => false, 'message' => 'Customer not found.'];
            }

            $stopping = $status === 'stopped';

            $customer->forceFill([
                'app_status' => $status,
                // Keep the message only while stopped; a reactivation note is pushed, not stored.
                'app_status_message_en' => $stopping ? $messageEn : null,
                'app_status_message_ar' => $stopping ? $messageAr : null,
                'app_status_changed_at' => now(),
            ])->save();

            $pushed = false;

            if ($push && ($messageEn || $messageAr)) {
                $this->publishNotification([
                    'sender_type' => 'admin',
                    'sender_id' => auth('admin')->id(),
                    'type' => 'app_status',
                    'audience_type' => 'selected',
                    'customer_ids' => [(int) $customer->id],
                    'title_en' => $stopping ? 'App access paused' : 'App access restored',
                    'title_ar' => $stopping ? 'تم إيقاف التطبيق مؤقتاً' : 'تمت إعادة تفعيل التطبيق',
                    'message_en' => $messageEn ?: $messageAr,
                    'message_ar' => $messageAr ?: $messageEn,
                ]);
                $pushed = true;
            }

            $name = $customer->full_name ?: $customer->username;

            return [
                'success' => true,
                'message' => ($stopping ? "App stopped for {$name}." : "App is active again for {$name}.")
                    . ($pushed ? ' The message was sent as a push notification.' : ''),
            ];
        } catch (Throwable $e) {
            report($e);

            return ['success' => false, 'message' => 'Unable to change the app status. Please try again.'];
        }
    }

    public function deleteCustomer(int $id): array
    {
        try {
            $customer = Customer::find($id);

            if (!$customer) {
                return [
                    'success' => false,
                    'message' => 'Customer not found.',
                ];
            }

            // Soft deletes the customer and all their data, and signs them out.
            $counts = app(Helper::class)->softDeleteCustomerData($customer);

            ActivityLogger::log('account_deleted', "Admin deleted customer \"{$customer->username}\" with all their data", $customer, $counts, null, 'customers');

            return [
                'success' => true,
                'message' => "Customer deleted with {$counts['quotes']} quote requests, "
                    . "{$counts['offers']} offers and {$counts['projects']} projects.",
            ];
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'message' => 'Unable to delete the customer. Please try again.',
            ];
        }
    }

    //Customer Managment End


    // Appliance Groups and Items Start

    public function showApplianceGroups(): array
    {
        try {
            $groups = ApplianceGroup::with('appliances')
                ->withCount('appliances')
                ->orderBy('sort_order')
                ->orderBy('name')
                ->paginate(10);

            return [
                'success' => true,
                'message' => 'Appliance groups retrieved successfully.',
                'groups' => $groups,
            ];
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'message' => 'Unable to retrieve appliance groups.',
                'groups' => null,
            ];
        }
    }

    public function createApplianceGroup(): array
    {
        $lastSortOrder = ApplianceGroup::max('sort_order') ?? 0;

        return [
            'success' => true,
            'message' => 'Appliance group form is ready.',
            'nextSortOrder' => $lastSortOrder + 1,
        ];
    }

    public function storeApplianceGroup(array $data): array
    {
        try {
            $group = DB::transaction(function () use ($data) {
                $group = new ApplianceGroup();

                $group->name = $data['name'];
                $group->ar_name = $data['ar_name'];
                $group->icon = $data['icon'] ?? null;
                $group->sort_order = $data['sort_order'] ?? 0;
                $group->is_active = (bool) $data['is_active'];

                $group->save();

                foreach ($data['appliances'] as $index => $item) {
                    $appliance = new Appliance();

                    $appliance->group_id = $group->id;
                    $appliance->name = $item['name'];
                    $appliance->ar_name = $item['ar_name'];
                    $appliance->watts = (int) $item['watts'];
                    $appliance->sort_order = $item['sort_order'] ?? $index;
                    $appliance->is_active = (bool) $item['is_active'];

                    $appliance->save();
                }

                return $group;
            });

            return [
                'success' => true,
                'message' => 'Appliance group and appliances created successfully.',
                'group' => $group,
            ];
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'message' => 'Unable to create the appliance group. Please try again.',
            ];
        }
    }
    public function editApplianceGroup(int $id): array
    {
        $group = ApplianceGroup::with('appliances')->find($id);

        if (!$group) {
            return [
                'success' => false,
                'message' => 'Appliance group not found.',
            ];
        }

        return [
            'success' => true,
            'message' => 'Appliance group retrieved successfully.',
            'group' => $group,
        ];
    }

    public function updateApplianceGroup(int $id, array $data): array
    {
        try {
            $result = DB::transaction(function () use ($id, $data) {
                $group = ApplianceGroup::find($id);

                if (!$group) {
                    return [
                        'success' => false,
                        'message' => 'Appliance group not found.',
                    ];
                }

                $group->name = $data['name'];
                $group->ar_name = $data['ar_name'];
                $group->icon = $data['icon'] ?? null;
                $group->sort_order = $data['sort_order'] ?? 0;
                $group->is_active = (bool) $data['is_active'];
                $group->save();

                $submittedIds = [];

                foreach ($data['appliances'] as $index => $item) {
                    if (!empty($item['id'])) {
                        $appliance = Appliance::where('group_id', $group->id)
                            ->whereKey($item['id'])
                            ->first();

                        if (!$appliance) {
                            return [
                                'success' => false,
                                'message' => 'An appliance does not belong to this group or no longer exists.',
                            ];
                        }

                        $submittedIds[] = $appliance->id;
                    } else {
                        $appliance = new Appliance();
                        $appliance->group_id = $group->id;
                    }

                    $appliance->name = $item['name'];
                    $appliance->ar_name = $item['ar_name'];
                    $appliance->watts = (int) $item['watts'];
                    $appliance->sort_order = $item['sort_order'] ?? $index;
                    $appliance->is_active = (bool) $item['is_active'];
                    $appliance->save();

                    if (empty($item['id'])) {
                        $submittedIds[] = $appliance->id;
                    }
                }

                $removedAppliances = Appliance::where('group_id', $group->id);

                if (!empty($submittedIds)) {
                    $removedAppliances->whereNotIn('id', $submittedIds);
                }

                /** @var \Illuminate\Database\Eloquent\Collection<int, Appliance> $removedRows */
                $removedRows = $removedAppliances->get();

                $removedRows->each(function (Appliance $appliance) {
                    app(Helper::class)->archiveItem($appliance, 'appliance', null, 'website');
                    $appliance->delete();
                });


                return [
                    'success' => true,
                    'message' => 'Appliance group and appliances updated successfully.',
                ];
            });

            return $result;
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'message' => 'Unable to update the appliance group. Please try again.',
            ];
        }
    }

    public function destroyApplianceGroup(int $id): array
    {
        try {
            return DB::transaction(function () use ($id) {
                $group = ApplianceGroup::find($id);

                if (!$group) {
                    return [
                        'success' => false,
                        'message' => 'Appliance group not found.',
                    ];
                }

                /** @var \Illuminate\Database\Eloquent\Collection<int, Appliance> $appliances */
                $appliances = Appliance::where('group_id', $group->id)->get();

                $appliances
                    ->each(function (Appliance $appliance) {
                        app(Helper::class)->archiveItem($appliance, 'appliance', null, 'website');
                        $appliance->delete();
                    });

                app(Helper::class)->archiveItem($group, 'appliance_group', null, 'website');
                $group->delete();

                return [
                    'success' => true,
                    'message' => 'Appliance group deleted successfully.',
                ];
            });
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'message' => 'Unable to delete the appliance group. Please try again.',
            ];
        }
    }

    //Appliance Groups and Items End

    //Supplier and Products Managment Start

    public function showSuppliers(): array
    {
        try {
            $suppliers = Supplier::withCount('products')->orderBy('name')->paginate(10);
            return ['success' => true, 'message' => 'Suppliers retrieved successfully.', 'suppliers' => $suppliers];
        } catch (Throwable $e) {
            Log::error('Unable to retrieve suppliers.', ['exception' => $e]);
            return ['success' => false, 'message' => 'Unable to retrieve suppliers.'];
        }
    }

    public function storeSupplier(array $data): array
    {
        try {
            $supplier = new Supplier();
            $supplier->name = trim($data['name']);
            $supplier->description = $data['description'] ?? null;
            $supplier->website = $data['website'] ?? null;
            $supplier->is_active = (bool) $data['is_active'];
            $supplier->save();
            return ['success' => true, 'message' => 'Supplier created successfully.', 'supplier' => $supplier];
        } catch (Throwable $e) {
            Log::error('Unable to create supplier.', ['exception' => $e]);
            return ['success' => false, 'message' => 'Unable to create supplier. Check whether the name already exists.'];
        }
    }

    public function editSupplier(int $id): array
    {
        $supplier = Supplier::find($id);
        return $supplier
            ? ['success' => true, 'message' => 'Supplier retrieved successfully.', 'supplier' => $supplier]
            : ['success' => false, 'message' => 'Supplier not found.'];
    }

    public function updateSupplier(int $id, array $data): array
    {
        try {
            $supplier = Supplier::find($id);
            if (!$supplier)
                return ['success' => false, 'message' => 'Supplier not found.'];
            $supplier->name = trim($data['name']);
            $supplier->description = $data['description'] ?? null;
            $supplier->website = $data['website'] ?? null;
            $supplier->is_active = (bool) $data['is_active'];
            $supplier->save();
            return ['success' => true, 'message' => 'Supplier updated successfully.', 'supplier' => $supplier];
        } catch (Throwable $e) {
            Log::error('Unable to update supplier.', ['supplier_id' => $id, 'exception' => $e]);
            return ['success' => false, 'message' => 'Unable to update supplier. Check whether the name already exists.'];
        }
    }

    public function destroySupplier(int $id): array
    {
        $supplier = Supplier::withCount('products')->find($id);
        if (!$supplier)
            return ['success' => false, 'message' => 'Supplier not found.'];
        if ($supplier->products_count > 0)
            return ['success' => false, 'message' => 'This supplier still has products. Delete or reassign its products first.'];
        app(Helper::class)->archiveItem($supplier, 'supplier', null, 'website');
        $supplier->delete();
        return ['success' => true, 'message' => 'Supplier deleted successfully.'];
    }

    public function showProducts(): array
    {
        try {
            $products = Product::with(['supplier', 'specs'])->orderBy('name')->paginate(10);
            $suppliers = Supplier::where('is_active', true)->orderBy('name')->get();
            return ['success' => true, 'message' => 'Products retrieved successfully.', 'products' => $products, 'suppliers' => $suppliers];
        } catch (Throwable $e) {
            Log::error('Unable to retrieve products.', ['exception' => $e]);
            return ['success' => false, 'message' => 'Unable to retrieve products.'];
        }
    }

    public function productFormData(): array
    {
        return ['success' => true, 'message' => 'Product form data retrieved successfully.', 'suppliers' => Supplier::where('is_active', true)->orderBy('name')->get()];
    }

    public function storeProduct(array $data): array
    {
        try {
            return DB::transaction(function () use ($data) {
                $product = new Product();
                $product->supplier_id = (int) $data['supplier_id'];
                $product->name = trim($data['name']);
                $product->model = isset($data['model']) ? trim($data['model']) : null;
                $product->type = $data['type'];
                $product->description = $data['description'] ?? null;
                $product->is_active = (bool) $data['is_active'];
                $product->save();
                $this->syncProductSpecs($product, $data['specs'] ?? []);
                return ['success' => true, 'message' => 'Product created successfully.', 'product' => $product];
            });
        } catch (Throwable $e) {
            Log::error('Unable to create product.', ['exception' => $e]);
            return ['success' => false, 'message' => 'Unable to create product.'];
        }
    }

    public function editProduct(int $id): array
    {
        $product = Product::with('specs')->find($id);
        if (!$product)
            return ['success' => false, 'message' => 'Product not found.'];
        return ['success' => true, 'message' => 'Product retrieved successfully.', 'product' => $product, 'suppliers' => Supplier::where('is_active', true)->orderBy('name')->get()];
    }

    public function updateProduct(int $id, array $data): array
    {
        try {
            return DB::transaction(function () use ($id, $data) {
                $product = Product::find($id);
                if (!$product)
                    return ['success' => false, 'message' => 'Product not found.'];
                $product->supplier_id = (int) $data['supplier_id'];
                $product->name = trim($data['name']);
                $product->model = isset($data['model']) ? trim($data['model']) : null;
                $product->type = $data['type'];
                $product->description = $data['description'] ?? null;
                $product->is_active = (bool) $data['is_active'];
                $product->save();
                $this->syncProductSpecs($product, $data['specs'] ?? []);
                return ['success' => true, 'message' => 'Product updated successfully.', 'product' => $product];
            });
        } catch (Throwable $e) {
            Log::error('Unable to update product.', ['product_id' => $id, 'exception' => $e]);
            return ['success' => false, 'message' => 'Unable to update product.'];
        }
    }

    public function destroyProduct(int $id): array
    {
        $product = Product::find($id);
        if (!$product)
            return ['success' => false, 'message' => 'Product not found.'];

        foreach ($product->specs as $spec) {
            app(Helper::class)->archiveItem($spec, 'product_spec', null, 'website');
        }
        app(Helper::class)->archiveItem($product, 'product', null, 'website');
        $product->delete();
        return ['success' => true, 'message' => 'Product deleted successfully.'];
    }

    private function syncProductSpecs(Product $product, array $specs): void
    {
        foreach ($product->specs as $spec) {
            app(Helper::class)->archiveItem($spec, 'product_spec', null, 'website');
        }
        $product->specs()->delete();
        $seen = [];
        foreach ($specs as $spec) {
            $name = trim((string) ($spec['spec_name'] ?? ''));
            $value = trim((string) ($spec['spec_value'] ?? ''));
            if ($name === '' && $value === '')
                continue;
            if ($name === '' || $value === '')
                throw new \InvalidArgumentException('Each specification needs both a name and a value.');
            $key = mb_strtolower($name);
            if (isset($seen[$key]))
                throw new \InvalidArgumentException('Specification names must be unique for each product.');
            $seen[$key] = true;
            $specModel = new ProductSpec();
            $specModel->product_id = $product->id;
            $specModel->spec_name = $name;
            $specModel->spec_value = $value;
            $specModel->save();
        }
    }


    //Supplier and Products Managment End

    //Company Carousel Start

    public function getCompanyCarouselEntries()
    {
        return CompanyCarousel::with('company')->orderBy('platform')->orderBy('sort_order')->orderByDesc('id')->paginate(10);
    }

    public function findCompanyCarouselEntry(int $id): ?CompanyCarousel
    {
        return CompanyCarousel::with('company')->find($id);
    }

    public function getCompaniesForCarouselSelect()
    {
        return SolarCompany::query()
            ->where('status', 'approved')
            ->where('is_active', 1)
            ->where('is_verified', 1)
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    public function getNextCompanyCarouselSortOrder(): int
    {
        return ((int) CompanyCarousel::max('sort_order')) + 1;
    }

    public function createCompanyCarouselEntry(array $data): array
    {
        try {
            // 1. Ensure the company exists, is approved, and is verified.
            $companyExists = SolarCompany::query()
                ->whereKey($data['company_id'])
                ->where('status', 'approved')
                ->where('is_verified', 1)
                ->exists();

            if (!$companyExists) {
                return [
                    'success' => false,
                    'message' => 'The selected company was not found or is not approved and verified.',
                ];
            }

            $newPlatform = $data['platform'];

            // 2. Get existing platform entries for this company.
            $existingPlatforms = CompanyCarousel::query()
                ->where('company_id', $data['company_id'])
                ->pluck('platform')
                ->toArray();

            // 3. Check platform conflicts.
            $hasConflict = match ($newPlatform) {
                // "both" is allowed only when the company has no existing entries.
                'both' => count($existingPlatforms) > 0,

                // "app" cannot coexist with another "app" or "both" entry.
                'app' => in_array('app', $existingPlatforms, true)
                    || in_array('both', $existingPlatforms, true),

                // "website" cannot coexist with another "website" or "both" entry.
                'website' => in_array('website', $existingPlatforms, true)
                    || in_array('both', $existingPlatforms, true),

                // Reject unsupported platform values.
                default => true,
            };

            if ($hasConflict) {
                $message = match ($newPlatform) {
                    'both' => 'This company already has a carousel entry. App and website cannot be selected.',
                    'app' => 'This company already has an entry for the mobile app.',
                    'website' => 'This company already has an entry for the website.',
                    default => 'The selected platform is invalid.',
                };

                return [
                    'success' => false,
                    'message' => $message,
                ];
            }

            // 4. Keep each display order to one company per platform.
            $plan = $this->planCompanyCarouselOrderMoves($data);

            if (!$plan['success']) {
                return $plan;
            }

            // 5. Create the carousel entry.
            $entry = new CompanyCarousel();

            $this->assignCompanyCarouselFields($entry, $data);

            DB::transaction(function () use ($entry, $plan) {
                $this->applyCompanyCarouselOrderMoves($plan['moves']);
                $entry->save();
            });

            return [
                'success' => true,
                'message' => 'Carousel entry created successfully.',
            ];
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'message' => 'Unable to create the carousel entry. Please try again.',
            ];
        }
    }

    public function updateCompanyCarouselEntry(int $id, array $data): array
    {
        try {
            $entry = CompanyCarousel::find($id);
            if (!$entry)
                return ['success' => false, 'message' => 'Carousel entry not found.'];
            if (!SolarCompany::whereKey($data['company_id'])->exists()) {
                return ['success' => false, 'message' => 'The selected company was not found.'];
            }
            $plan = $this->planCompanyCarouselOrderMoves($data, $id);
            if (!$plan['success']) {
                return $plan;
            }
            $this->assignCompanyCarouselFields($entry, $data);
            DB::transaction(function () use ($entry, $plan) {
                $this->applyCompanyCarouselOrderMoves($plan['moves']);
                $entry->save();
            });
            return ['success' => true, 'message' => 'Carousel entry updated successfully.'];
        } catch (Throwable $e) {
            report($e);
            return ['success' => false, 'message' => 'Unable to update the carousel entry. Please try again.'];
        }
    }

    public function toggleCompanyCarouselEntry(int $id): array
    {
        $entry = CompanyCarousel::find($id);
        if (!$entry) {
            return ['success' => false, 'message' => 'Carousel entry not found.'];
        }

        $entry->is_active = !$entry->is_active;

        // The eye also shows/hides the company itself in the app (/companies, /main-data, ...).
        DB::transaction(function () use ($entry) {
            $entry->save();
            SolarCompany::whereKey($entry->company_id)->update(['on_app' => $entry->is_active]);
        });

        // The website home caches its "N verified companies" count for 5 minutes.
        Cache::forget('home:verified-count');

        return ['success' => true, 'message' => $entry->is_active
            ? 'Company is active again in the carousel and the app.'
            : 'Company hidden from the carousel and the app.'];
    }

    public function deleteCompanyCarouselEntry(int $id): array
    {
        try {
            $entry = CompanyCarousel::find($id);
            if (!$entry)
                return ['success' => false, 'message' => 'Carousel entry not found.'];
            app(Helper::class)->archiveItem($entry, 'company_carousel', null, 'website');
            $entry->delete();
            return ['success' => true, 'message' => 'Carousel entry deleted successfully.'];
        } catch (Throwable $e) {
            report($e);
            return ['success' => false, 'message' => 'Unable to delete the carousel entry. Please try again.'];
        }
    }

    private function assignCompanyCarouselFields(CompanyCarousel $entry, array $data): void
    {
        $entry->company_id = (int) $data['company_id'];
        $entry->platform = $data['platform'];
        $entry->is_sponsored = (bool) ($data['is_sponsored'] ?? false);
        $entry->sort_order = (int) $data['sort_order'];
        $entry->interval_seconds = (int) $data['interval_seconds'];
        $entry->is_active = (bool) ($data['is_active'] ?? false);
        $entry->starts_at = $data['starts_at'] ?? null;
        $entry->ends_at = $data['ends_at'] ?? null;
    }

    /**
     * Two entries clash when they share an order on the same platform, so "both" clashes with
     * everything. Returns the other companies' new orders, or what the form needs to ask for them.
     */
    private function planCompanyCarouselOrderMoves(array $data, ?int $entryId = null): array
    {
        $order = (int) $data['sort_order'];
        $overlaps = fn(string $a, string $b) => $a === $b || $a === 'both' || $b === 'both';

        /** @var \Illuminate\Database\Eloquent\Collection<int, CompanyCarousel> $others */
        $others = CompanyCarousel::with('company:id,name')->where('id', '!=', (int) $entryId)->get();
        $clashes = $others->filter(fn(CompanyCarousel $other) => $other->sort_order === $order && $overlaps($other->platform, $data['platform']));

        if ($clashes->isEmpty()) {
            return ['success' => true, 'moves' => []];
        }

        $taken = $others->diff($clashes)->map(fn(CompanyCarousel $other) => [$other->platform, $other->sort_order])->values()->all();
        $isFree = function (string $platform, int $value) use (&$taken, $overlaps): bool {
            foreach ($taken as [$takenPlatform, $takenOrder]) {
                if ($takenOrder === $value && $overlaps($takenPlatform, $platform)) {
                    return false;
                }
            }

            return true;
        };

        $moves = [];
        $rows = [];
        $problem = null;

        foreach ($clashes as $clash) {
            $target = $data['order_moves'][$clash->id] ?? null;

            if (filled($target)) {
                if ((int) $target !== $order && $isFree($clash->platform, (int) $target)) {
                    $moves[$clash->id] = (int) $target;
                } else {
                    $problem = "Display order {$target} is already used. Choose another order for {$clash->company?->name}.";
                }
            }

            $suggested = $moves[$clash->id] ?? $order + 1;
            while (!isset($moves[$clash->id]) && !$isFree($clash->platform, $suggested)) {
                $suggested++;
            }
            $taken[] = [$clash->platform, $suggested];

            $rows[] = [
                'id' => $clash->id,
                'company' => $clash->company?->name ?? 'Company #' . $clash->company_id,
                'platform' => ['both' => 'App and website', 'app' => 'Mobile app', 'website' => 'Website'][$clash->platform] ?? $clash->platform,
                'suggested' => $suggested,
            ];
        }

        if (count($moves) === $clashes->count()) {
            return ['success' => true, 'moves' => $moves];
        }

        return [
            'success' => false,
            'message' => $problem ?? "Display order {$order} is already used. Change the other company's order below, or choose another order.",
            'order_clash' => ['order' => $order, 'entries' => $rows],
        ];
    }

    private function applyCompanyCarouselOrderMoves(array $moves): void
    {
        foreach ($moves as $id => $order) {
            CompanyCarousel::find($id)?->update(['sort_order' => $order]);
        }
    }

    //App Slider Start

    private const SLIDER_IMAGE_DIR = 'main/images/sliders';

    public function getAppSliders(array $filters = [])
    {
        $now = now();

        return AppSlider::query()
            ->with('creator:id,username')
            ->when(!empty($filters['search']), function ($query) use ($filters) {
                $term = '%' . $filters['search'] . '%';
                $query->where(fn($q) => $q->where('name', 'like', $term)
                    ->orWhere('description_en', 'like', $term)
                    ->orWhere('description_ar', 'like', $term));
            })
            ->when(($filters['state'] ?? '') === 'live', fn($q) => $q->currentlyVisible())
            ->when(($filters['state'] ?? '') === 'scheduled', fn($q) => $q->where('is_active', true)->where('starts_at', '>', $now))
            ->when(($filters['state'] ?? '') === 'expired', fn($q) => $q->where('is_active', true)->where('ends_at', '<', $now))
            ->when(($filters['state'] ?? '') === 'inactive', fn($q) => $q->where('is_active', false))
            ->orderBy('sort_order')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();
    }

    public function getAppSliderMetrics(): array
    {
        return [
            'total' => AppSlider::count(),
            'live' => AppSlider::currentlyVisible()->count(),
            'scheduled' => AppSlider::where('is_active', true)->where('starts_at', '>', now())->count(),
            'inactive' => AppSlider::where('is_active', false)->count(),
        ];
    }

    public function findAppSlider(int $id): ?AppSlider
    {
        return AppSlider::find($id);
    }

    public function getNextAppSliderSortOrder(): int
    {
        return ((int) AppSlider::max('sort_order')) + 1;
    }

    public function createAppSlider(array $data, ?\Illuminate\Http\UploadedFile $image, ?int $adminId): array
    {
        try {
            if (!$image) {
                return ['success' => false, 'message' => 'Please upload a slide image.'];
            }

            $slider = new AppSlider();
            $this->assignAppSliderFields($slider, $data);
            $this->storeAppSliderImage($slider, $image);
            $slider->created_by = $adminId;
            $slider->save();
            AppSlider::clearCache();

            return ['success' => true, 'message' => 'Slide created successfully.'];
        } catch (Throwable $e) {
            report($e);
            return ['success' => false, 'message' => 'Unable to create the slide. Please try again.'];
        }
    }

    public function updateAppSlider(int $id, array $data, ?\Illuminate\Http\UploadedFile $image): array
    {
        try {
            $slider = AppSlider::find($id);
            if (!$slider) {
                return ['success' => false, 'message' => 'Slide not found.'];
            }

            $oldImage = $slider->image_path;
            $this->assignAppSliderFields($slider, $data);

            if ($image) {
                $this->storeAppSliderImage($slider, $image);
            }

            $slider->save();
            AppSlider::clearCache();

            // Remove the replaced file only after the new one is saved.
            if ($image && $oldImage && $oldImage !== $slider->image_path) {
                $this->deleteAppSliderImageFile($oldImage);
            }

            return ['success' => true, 'message' => 'Slide updated successfully.'];
        } catch (Throwable $e) {
            report($e);
            return ['success' => false, 'message' => 'Unable to update the slide. Please try again.'];
        }
    }

    public function toggleAppSlider(int $id): array
    {
        $slider = AppSlider::find($id);
        if (!$slider) {
            return ['success' => false, 'message' => 'Slide not found.'];
        }

        $slider->is_active = !$slider->is_active;
        $slider->save();
        AppSlider::clearCache();

        return ['success' => true, 'message' => $slider->is_active ? 'Slide activated.' : 'Slide hidden from the app.'];
    }

    public function deleteAppSlider(int $id): array
    {
        try {
            $slider = AppSlider::find($id);
            if (!$slider) {
                return ['success' => false, 'message' => 'Slide not found.'];
            }

            // Soft delete: the image file stays so the slide can be restored from the archive.
            app(Helper::class)->archiveItem($slider, 'app_slider', null, 'website');
            $slider->delete();
            AppSlider::clearCache();

            return ['success' => true, 'message' => 'Slide deleted successfully.'];
        } catch (Throwable $e) {
            report($e);
            return ['success' => false, 'message' => 'Unable to delete the slide. Please try again.'];
        }
    }

    private function assignAppSliderFields(AppSlider $slider, array $data): void
    {
        $slider->name = trim($data['name']);
        $slider->description_ar = filled($data['description_ar'] ?? null) ? trim($data['description_ar']) : null;
        $slider->description_en = filled($data['description_en'] ?? null) ? trim($data['description_en']) : null;
        $slider->company_id = $data['company_id'] ?? null;
        $slider->platform = $data['platform'];
        $slider->placement = $data['placement'];
        $slider->is_sponsored = (bool) ($data['is_sponsored'] ?? false);
        $slider->link_url = !empty($data['has_link']) && filled($data['link_url'] ?? null) ? trim($data['link_url']) : null;
        $slider->interval_seconds = (int) $data['interval_seconds'];
        $slider->sort_order = (int) $data['sort_order'];
        $slider->is_active = (bool) ($data['is_active'] ?? false);
        $slider->starts_at = $data['starts_at'] ?? null;
        $slider->ends_at = $data['ends_at'] ?? null;
    }

    private function storeAppSliderImage(AppSlider $slider, \Illuminate\Http\UploadedFile $image): void
    {
        $stored = Helper::storeOptimizedImage($image, self::SLIDER_IMAGE_DIR, 1280, 88);
        $slider->image_path = $stored['path'];
        $slider->image_width = $stored['width'];
        $slider->image_height = $stored['height'];
    }

    private function deleteAppSliderImageFile(string $relativePath): void
    {
        // Only ever delete inside the slider folder.
        if (Str::startsWith($relativePath, self::SLIDER_IMAGE_DIR . '/')) {
            \Illuminate\Support\Facades\File::delete(public_path($relativePath));
        }
    }

    //App Slider End

    //Privacy & Terms Start

    public function getLegalSections(string $page)
    {
        return LegalSection::query()->forPage($page)->get();
    }

    public function findLegalSection(int $id): ?LegalSection
    {
        return LegalSection::find($id);
    }

    public function createLegalSection(string $page, array $data, ?int $adminId): array
    {
        try {
            if (!LegalSection::where('page', $page)->exists()) {
                return ['success' => false, 'message' => 'Load the current text first, then add sections to it.'];
            }

            $section = new LegalSection(['page' => $page, 'type' => $data['type']]);
            $section->sort_order = $this->nextLegalSortOrder($page, $data['type']);
            $section->created_by = $adminId;

            if (!$this->assignLegalFields($section, $data)) {
                return ['success' => false, 'message' => 'Enter the text in both English and Arabic.'];
            }

            $section->save();
            $this->touchLegalPageDate($page, $data);

            return ['success' => true, 'message' => 'Section added successfully.'];
        } catch (Throwable $e) {
            report($e);
            return ['success' => false, 'message' => 'Unable to add the section. Please try again.'];
        }
    }

    public function updateLegalSection(int $id, array $data): array
    {
        try {
            $section = LegalSection::find($id);
            if (!$section) {
                return ['success' => false, 'message' => 'Section not found.'];
            }

            if (!$this->assignLegalFields($section, $data)) {
                return ['success' => false, 'message' => 'Enter the text in both English and Arabic.'];
            }

            // Moving to the other type places it at the end of that group.
            if ($section->isDirty('type')) {
                $section->sort_order = $this->nextLegalSortOrder($section->page, $section->type);
            }

            $section->save();
            $this->touchLegalPageDate($section->page, $data);

            return ['success' => true, 'message' => 'Section updated successfully.'];
        } catch (Throwable $e) {
            report($e);
            return ['success' => false, 'message' => 'Unable to update the section. Please try again.'];
        }
    }

    public function toggleLegalSection(int $id): array
    {
        $section = LegalSection::find($id);
        if (!$section || $section->isHeader()) {
            return ['success' => false, 'message' => 'Section not found.'];
        }

        $section->is_active = !$section->is_active;
        $section->save();
        $this->touchLegalPageDate($section->page);

        return ['success' => true, 'message' => $section->is_active ? 'Section is now shown on the website.' : 'Section hidden from the website.'];
    }

    public function moveLegalSection(int $id, string $direction): array
    {
        $section = LegalSection::find($id);
        if (!$section || $section->isHeader()) {
            return ['success' => false, 'message' => 'Section not found.'];
        }

        $ids = LegalSection::query()->forPage($section->page)->where('type', $section->type)->pluck('id')->all();
        $from = array_search($section->id, $ids, true);
        $to = $direction === 'up' ? $from - 1 : $from + 1;

        if (!isset($ids[$to])) {
            return ['success' => true, 'message' => 'Section is already in that position.'];
        }

        [$ids[$from], $ids[$to]] = [$ids[$to], $ids[$from]];

        // Bulk update: reordering is not worth an activity log row per section.
        foreach ($ids as $index => $sectionId) {
            LegalSection::whereKey($sectionId)->update(['sort_order' => $index + 1]);
        }

        return ['success' => true, 'message' => 'Section moved.'];
    }

    public function deleteLegalSection(int $id): array
    {
        try {
            $section = LegalSection::find($id);
            if (!$section || $section->isHeader()) {
                return ['success' => false, 'message' => 'The page header cannot be deleted. Edit it instead.'];
            }

            app(Helper::class)->archiveItem($section, 'legal_section', null, 'website');
            $section->delete();
            $this->touchLegalPageDate($section->page);

            return ['success' => true, 'message' => 'Section deleted successfully.'];
        } catch (Throwable $e) {
            report($e);
            return ['success' => false, 'message' => 'Unable to delete the section. Please try again.'];
        }
    }

    /** Replaces a page's sections with the built-in text. The replaced ones go to Archives. */
    public function loadLegalDefaults(string $page): array
    {
        try {
            $count = DB::transaction(function () use ($page) {
                foreach (LegalSection::where('page', $page)->get() as $section) {
                    app(Helper::class)->archiveItem($section, 'legal_section', null, 'website');
                    $section->delete();
                }

                return LegalDefaults::seed($page);
            });

            ActivityLogger::log('updated', 'Loaded the built-in text of ' . LegalSection::PAGES[$page], null, ['sections' => $count], null, 'app');

            return ['success' => true, 'message' => 'The current text was loaded. You can now edit it.'];
        } catch (Throwable $e) {
            report($e);
            return ['success' => false, 'message' => 'Unable to load the current text. Please try again.'];
        }
    }

    /** Returns false when a language was left without real text. */
    private function assignLegalFields(LegalSection $section, array $data): bool
    {
        $section->title_en = trim($data['title_en']);
        $section->title_ar = trim($data['title_ar']);

        if ($section->isHeader()) {
            $section->eyebrow_en = filled($data['eyebrow_en'] ?? null) ? trim($data['eyebrow_en']) : null;
            $section->eyebrow_ar = filled($data['eyebrow_ar'] ?? null) ? trim($data['eyebrow_ar']) : null;
            $section->body_en = trim(strip_tags($data['body_en']));
            $section->body_ar = trim(strip_tags($data['body_ar']));
            $section->last_updated = $data['last_updated'];
        } else {
            $section->type = $data['type'] ?? $section->type;
            $section->body_en = $this->cleanLegalBody($data['body_en']);
            $section->body_ar = $this->cleanLegalBody($data['body_ar']);
            $section->is_active = (bool) ($data['is_active'] ?? false);
        }

        return $section->body_en !== '' && $section->body_ar !== '';
    }

    private function cleanLegalBody(string $html): string
    {
        // The editor turns spaces into non-breaking ones, which stops lines wrapping.
        $html = Helper::sanitizeRichText(str_replace(['&nbsp;', "\u{00A0}"], ' ', $html), true);

        return trim(strip_tags($html)) === '' ? '' : $html;
    }

    private function nextLegalSortOrder(string $page, string $type): int
    {
        return ((int) LegalSection::where('page', $page)->where('type', $type)->max('sort_order')) + 1;
    }

    /** A content change updates "Last updated" unless the admin unticked it. Header dates are set by hand. */
    private function touchLegalPageDate(string $page, array $data = []): void
    {
        if (!($data['bump_date'] ?? true)) {
            return;
        }

        LegalSection::where('page', $page)->where('type', 'header')->update(['last_updated' => now()->toDateString()]);
    }

    //Privacy & Terms End

    //App Versions Start

    public function getAppVersions()
    {
        return AppVersion::query()
            ->with('creator:id,username')
            ->orderBy('platform')
            ->get();
    }

    public function findAppVersion(int $id): ?AppVersion
    {
        return AppVersion::find($id);
    }

    public function createAppVersion(array $data): array
    {
        try {
            $version = new AppVersion();
            $this->assignAppVersionFields($version, $data);
            $version->created_by = auth('admin')->id();
            $version->save();

            return [
                'success' => true,
                'message' => AppVersion::PLATFORMS[$version->platform] . ' app version saved successfully.',
            ];
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'message' => 'Unable to save the app version. Please try again.',
            ];
        }
    }

    public function updateAppVersion(int $id, array $data): array
    {
        try {
            $version = AppVersion::find($id);

            if (!$version) {
                return ['success' => false, 'message' => 'App version not found.'];
            }

            $this->assignAppVersionFields($version, $data);
            $version->save();

            return [
                'success' => true,
                'message' => AppVersion::PLATFORMS[$version->platform] . ' app version updated successfully.',
            ];
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'message' => 'Unable to update the app version. Please try again.',
            ];
        }
    }

    public function deleteAppVersion(int $id): array
    {
        try {
            $version = AppVersion::find($id);

            if (!$version) {
                return ['success' => false, 'message' => 'App version not found.'];
            }

            app(Helper::class)->archiveItem($version, 'app_version', null, 'website');
            $version->delete();

            return ['success' => true, 'message' => 'App version deleted successfully.'];
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'message' => 'Unable to delete the app version. Please try again.',
            ];
        }
    }

    private function assignAppVersionFields(AppVersion $version, array $data): void
    {
        $version->platform = $data['platform'];
        $version->minimum_version = $data['minimum_version'];
        $version->app_url = $data['app_url'];
        $version->force_update = (bool) ($data['force_update'] ?? false);
        $version->description_en = $data['description_en'] ?? null;
        $version->description_ar = $data['description_ar'] ?? null;
    }

    //App Versions End

    //APK Direct Download Start

    public function storeApkChunk(string $uploadId, int $index, string $chunkPath): array
    {
        try {
            ApkDownload::storeChunk($uploadId, $index, $chunkPath);

            return ['success' => true, 'message' => 'Chunk saved.'];
        } catch (Throwable $e) {
            report($e);

            return ['success' => false, 'message' => 'Upload failed. Please try again.'];
        }
    }

    public function finishApkUpload(string $uploadId, int $total, ?string $version): array
    {
        try {
            ApkDownload::assemble($uploadId, $total);

            Setting::set('apk_version', $version);
            Setting::set('apk_uploaded_at', now()->toDateTimeString());
            ApkDownload::forgetCache();

            return ['success' => true, 'message' => 'APK uploaded successfully.'];
        } catch (\RuntimeException $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        } catch (Throwable $e) {
            report($e);

            return ['success' => false, 'message' => 'Unable to save the APK. Please try again.'];
        }
    }

    public function setApkDownloadEnabled(bool $enabled): array
    {
        if ($enabled && !is_file(ApkDownload::path())) {
            return ['success' => false, 'message' => 'Upload an APK before showing the download button.'];
        }

        Setting::set('apk_download_enabled', $enabled ? '1' : '0');
        ApkDownload::forgetCache();

        return [
            'success' => true,
            'message' => $enabled
                ? 'The Direct Download button is now shown on the home page.'
                : 'The Direct Download button is now hidden.',
        ];
    }

    public function deleteApk(): array
    {
        try {
            ApkDownload::delete();
            Setting::set('apk_download_enabled', '0');
            Setting::set('apk_version', null);
            Setting::set('apk_uploaded_at', null);
            ApkDownload::forgetCache();

            return ['success' => true, 'message' => 'APK deleted. The download button is hidden.'];
        } catch (Throwable $e) {
            report($e);

            return ['success' => false, 'message' => 'Unable to delete the APK. Please try again.'];
        }
    }

    public function setPlayStoreButtonEnabled(bool $enabled): array
    {
        Setting::set('play_store_button_enabled', $enabled ? '1' : '0');
        cache()->forget(Setting::PLAY_STORE_BUTTON_CACHE_KEY);

        return [
            'success' => true,
            'message' => $enabled
                ? 'The Google Play button is now shown on the home page.'
                : 'The Google Play button is now hidden on the home page.',
        ];
    }

    //APK Direct Download End

    // Call from your existing public/mobile home-data repository/service.
    public function getCompanyCarouselForPlatform(string $platform)
    {
        abort_unless(in_array($platform, ['app', 'website'], true), 422);
        /** @var \Illuminate\Database\Eloquent\Collection<int, CompanyCarousel> $entries */
        $entries = CompanyCarousel::currentlyVisible()
            ->whereIn('platform', [$platform, 'both'])
            ->with('company')->orderBy('sort_order')->orderBy('id')->get();

        return $entries
            ->map(fn(CompanyCarousel $entry) => [
                'carousel_id' => $entry->id,
                'company_id' => $entry->company_id,
                'company' => $entry->company,
                'sort_order' => $entry->sort_order,
                'interval_seconds' => $entry->interval_seconds,
                'platform' => $entry->platform,
            ]);
    }

    //Company Carousel End

    //Quote Requests Start

    public function getQuoteRequests(array $filters = []): LengthAwarePaginator
    {
        $query = Quote::query()
            ->with([
                'customer',
                'company',
                'project:id,quote_id,company_id,status,progress_percent',
                // SunXFinder commission column: admin only.
                'acceptedOffer:id,quote_id,company_id,price,currency,commission_type,commission_rate,commission_amount,status',
            ])
            ->withCount('companyQuotations')
            ->when(!empty($filters['status']), function ($query) use ($filters) {
                $query->where('status', $filters['status']);
            })
            ->when(!empty($filters['search']), function ($query) use ($filters) {
                $search = trim($filters['search']);

                $query->where(function ($q) use ($search) {
                    if (ctype_digit($search)) {
                        $q->orWhere('id', (int) $search)
                            ->orWhere('customer_id', (int) $search);
                    }

                    $q->orWhere('quote_name', 'like', "%{$search}%")
                        ->orWhere('estimated_load', 'like', "%{$search}%")
                        ->orWhere('message', 'like', "%{$search}%")
                        ->orWhereHas('customer', function ($customerQuery) use ($search) {
                            // tbl_customers has full_name/username, not name.
                            $customerQuery
                                ->where('full_name', 'like', "%{$search}%")
                                ->orWhere('username', 'like', "%{$search}%")
                                ->orWhere('email', 'like', "%{$search}%")
                                ->orWhere('phone', 'like', "%{$search}%");
                        })
                        ->orWhereHas('company', function ($companyQuery) use ($search) {
                            $companyQuery->where('name', 'like', "%{$search}%");
                        });
                });
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        return $query->paginate(10)->withQueryString();
    }

    public function getQuoteRequestMetrics(): array
    {
        $query = Quote::query();

        return [
            'total' => (clone $query)->count(),
            'pending' => (clone $query)->where('status', 'pending')->count(),
            // Pending requests no company has answered yet.
            'awaiting_offers' => (clone $query)->where('status', 'pending')->doesntHave('companyQuotations')->count(),
            'in_progress' => (clone $query)->where('status', 'accepted')->count(),
            'completed' => (clone $query)->where('status', 'completed')->count(),
        ];
    }

    public function getQuoteRequestById(int $id): ?Quote
    {
        return Quote::query()
            ->with([
                'customer',
                'company',
                // Every offer received, cheapest first, with the company that sent it.
                'companyQuotations' => fn($q) => $q->with('company:id,name,city,phone,is_verified')->orderBy('price'),
                'project.milestones',
                'project.updates',
            ])
            ->withCount('companyQuotations')
            ->find($id);
    }

    /**
     * Customers with their latest Terms acceptance, newest acceptance first.
     * status: current (accepted $currentVersion) | outdated (an older version) | never.
     */
    public function getTermsAcceptanceCustomers(array $filters, ?string $currentVersion): LengthAwarePaginator
    {
        $query = Customer::query()
            ->with('latestTermsAcceptance')
            ->withCount('termsAcceptances');

        match ($filters['status'] ?? null) {
            'current' => $query->where('terms_accepted_version', $currentVersion),
            'outdated' => $query->whereNotNull('terms_accepted_version')
                ->where('terms_accepted_version', '!=', (string) $currentVersion),
            'never' => $query->whereNull('terms_accepted_version'),
            default => null,
        };

        if (!empty($filters['search'])) {
            $search = '%' . addcslashes($filters['search'], '%_\\') . '%';
            $query->where(fn($q) => $q
                ->where('full_name', 'like', $search)
                ->orWhere('username', 'like', $search)
                ->orWhere('phone', 'like', $search)
                ->orWhere('email', 'like', $search));
        }

        return $query
            ->orderByRaw('terms_accepted_at IS NULL')
            ->orderByDesc('terms_accepted_at')
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString();
    }

    public function getTermsAcceptanceMetrics(?string $currentVersion): array
    {
        $customers = Customer::query();

        return [
            'customers' => (clone $customers)->count(),
            'current' => $currentVersion ? (clone $customers)->where('terms_accepted_version', $currentVersion)->count() : 0,
            'outdated' => (clone $customers)->whereNotNull('terms_accepted_version')
                ->where('terms_accepted_version', '!=', (string) $currentVersion)->count(),
            'never' => (clone $customers)->whereNull('terms_accepted_version')->count(),
            'today' => CustomerTermsAcceptance::query()->where('accepted_at', '>=', today())->count(),
        ];
    }

    /** One customer (deleted ones too) and every acceptance, newest first. */
    public function getCustomerTermsHistory(int $customerId): ?array
    {
        $customer = Customer::withTrashed()->find($customerId);

        if (!$customer) {
            return null;
        }

        return [
            'customer' => $customer,
            'acceptances' => CustomerTermsAcceptance::query()
                ->where('customer_id', $customerId)
                ->orderByDesc('accepted_at')
                ->orderByDesc('id')
                ->get(),
        ];
    }

    /** Every acceptance row (the legal record) for the CSV export, oldest first. */
    public function termsAcceptancesForExport(array $filters)
    {
        return CustomerTermsAcceptance::query()
            ->with(['customer:id,username,full_name,phone,email'])
            ->when(!empty($filters['customer_id']), fn($q) => $q->where('customer_id', $filters['customer_id']))
            ->orderBy('accepted_at')
            ->orderBy('id')
            ->lazy(500);
    }

    public function getAdminProjects(array $filters = []): LengthAwarePaginator
    {
        $query = $this->adminProjectsQuery($filters)
            ->with([
                'company' => fn($q) => $q->withTrashed(),
                'customer' => fn($q) => $q->withTrashed(),
                'quote',
            ])
            ->select('tbl_projects.*')
            ->selectSub(
                DB::table('tbl_project_updates')
                    ->selectRaw('MAX(created_at)')
                    ->whereColumn('project_id', 'tbl_projects.id')
                    ->whereNull('deleted_at'),
                'last_update_at'
            )
            ->orderByRaw($this->projectLastActivitySql() . ' DESC')
            ->orderByDesc('tbl_projects.id');

        return $query->paginate(25)->withQueryString();
    }

    public function getAdminProjectById(int $id): ?Project
    {
        return Project::query()
            ->with([
                'company' => fn($q) => $q->withTrashed(),
                'customer' => fn($q) => $q->withTrashed(),
                'quote',
                'companyQuotation',
                'milestones',
                'updates',
            ])
            ->find($id);
    }

    public function getAdminProjectMetrics(): array
    {
        $query = Project::query();

        return [
            'total' => (clone $query)->count(),
            'accepted' => (clone $query)->where('status', 'accepted')->count(),
            'in_progress' => (clone $query)->where('status', 'in_progress')->count(),
            'handover_pending' => (clone $query)->where('status', Project::HANDOVER_PENDING)->count(),
            'completed' => (clone $query)->where('status', 'completed')->count(),
            'stalled' => (clone $query)
                ->whereIn('status', ['accepted', 'in_progress'])
                ->whereRaw($this->projectLastActivitySql() . ' < ?', [now()->subDays(ReportPeriod::STALLED_DAYS)])
                ->count(),
        ];
    }

    public function getAdminProjectCompanies()
    {
        return SolarCompany::withTrashed()->orderBy('name')->get(['id', 'name', 'deleted_at']);
    }

    private function adminProjectsQuery(array $filters)
    {
        return Project::query()
            ->when(!empty($filters['status']), fn($q) => $q->where('status', $filters['status']))
            ->when(!empty($filters['company_id']), fn($q) => $q->where('company_id', (int) $filters['company_id']))
            ->when(!empty($filters['customer']), function ($query) use ($filters) {
                $search = trim($filters['customer']);
                $query->where(function ($q) use ($search) {
                    if (ctype_digit($search)) {
                        $q->orWhere('customer_id', (int) $search);
                    }

                    $q->orWhereHas('customer', function ($customerQuery) use ($search) {
                        $customerQuery->withTrashed()
                            ->where('full_name', 'like', "%{$search}%")
                            ->orWhere('username', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%")
                            ->orWhere('phone', 'like', "%{$search}%");
                    });
                });
            })
            ->when(!empty($filters['search']), function ($query) use ($filters) {
                $search = trim($filters['search']);
                $query->where(function ($q) use ($search) {
                    if (ctype_digit($search)) {
                        $q->orWhere('tbl_projects.id', (int) $search)
                            ->orWhere('quote_id', (int) $search);
                    }

                    $q->orWhereHas('quote', fn($quoteQuery) => $quoteQuery->where('quote_name', 'like', "%{$search}%"))
                        ->orWhereHas('company', fn($companyQuery) => $companyQuery->withTrashed()->where('name', 'like', "%{$search}%"));
                });
            })
            ->when(!empty($filters['last_activity_from']), fn($q) => $q->whereRaw(
                $this->projectLastActivitySql() . ' >= ?',
                [Carbon::parse($filters['last_activity_from'])->startOfDay()]
            ))
            ->when(!empty($filters['last_activity_to']), fn($q) => $q->whereRaw(
                $this->projectLastActivitySql() . ' <= ?',
                [Carbon::parse($filters['last_activity_to'])->endOfDay()]
            ))
            ->when(!empty($filters['stalled']), fn($q) => $q
                ->whereIn('status', ['accepted', 'in_progress'])
                ->whereRaw($this->projectLastActivitySql() . ' < ?', [now()->subDays(ReportPeriod::STALLED_DAYS)]));
    }

    private function projectLastActivitySql(): string
    {
        return 'COALESCE((SELECT MAX(pu.created_at) FROM tbl_project_updates pu WHERE pu.project_id = tbl_projects.id AND pu.deleted_at IS NULL), tbl_projects.updated_at)';
    }

    /** Hours before the company of the same stalled project can be emailed again. */
    public const PROJECT_REMINDER_COOLDOWN_HOURS = 24;

    /** Most stalled projects one "Email all" press will handle. */
    public const PROJECT_REMINDER_BATCH_LIMIT = 200;

    /** When the company was last reminded about this project (null if never or the cooldown has passed). */
    public function getProjectRemindedAt(int $projectId): ?Carbon
    {
        $at = Cache::get("project-reminded:{$projectId}");

        return $at ? Carbon::parse($at) : null;
    }

    /** Same as getProjectRemindedAt for a page of projects: [project id => Carbon]. */
    public function getProjectsRemindedAt(array $projectIds): array
    {
        $remindedAt = [];

        foreach (array_unique(array_map('intval', $projectIds)) as $id) {
            if ($at = $this->getProjectRemindedAt($id)) {
                $remindedAt[$id] = $at;
            }
        }

        return $remindedAt;
    }

    /**
     * wa.me link to the company of a stalled project, with an Arabic + English message ready to send
     * from SunXFinder's WhatsApp. Logged in the Activity log when the admin opens it.
     */
    public function whatsappStalledProject(int $id, ?string $note = null): array
    {
        $project = $this->adminProjectsQuery(['stalled' => 1])
            ->with(['company' => fn($q) => $q->withTrashed(), 'quote'])
            ->select('tbl_projects.*')
            ->selectRaw($this->projectLastActivitySql() . ' as last_activity_at')
            ->where('tbl_projects.id', $id)
            ->first();

        if (!$project) {
            return ['success' => false, 'message' => 'This project is not stalled any more, so no WhatsApp message is needed.'];
        }

        $company = $project->company;
        $number = WhatsApp::companyNumber($company);

        if (!$number) {
            return ['success' => false, 'message' => 'This company has no valid phone or WhatsApp number.'];
        }

        $note = trim((string) $note) ?: null;
        $idleDays = (int) Carbon::parse($project->last_activity_at)->diffInDays(now());
        $progress = max(0, min(100, (int) $project->progress_percent));
        $reference = OfferWithdrawal::reference((int) $project->quote_id);
        $name = $project->quote?->quote_name ? " ({$project->quote->quote_name})" : '';
        $url = route('company.projects.show', $project->id);
        $support = WhatsApp::supportNumberLabel();

        $text = implode("\n", array_filter([
            "السلام عليكم {$company->name}،",
            "معكم فريق SunXFinder. لم يُسجَّل أي تحديث على المشروع رقم {$project->id}{$name} الخاص بالطلب {$reference} منذ {$idleDays} يوماً (نسبة الإنجاز {$progress}%).",
            'نرجو إضافة تحديث للتقدم من لوحة الشركة اليوم، فالعميل يتابع التركيب من التطبيق:',
            $url,
            'وإن كان هناك ما يؤخر العمل، يُرجى الرد على هذه الرسالة.',
            '',
            "Hello {$company->name},",
            "This is the SunXFinder team. Project #{$project->id}{$name} for request {$reference} has had no update for {$idleDays} days (progress {$progress}%).",
            'Please post a progress update in your company panel today. The customer follows the installation in the app:',
            $url,
            'If something is holding the work up, just reply to this message.',
            $note ? "\nرسالة / Message:\n{$note}" : null,
            '',
            '— SunXFinder' . ($support ? " {$support}" : ''),
        ], fn($line) => $line !== null));

        ActivityLogger::log('whatsapp_opened', "Admin opened WhatsApp to {$company->name} about stalled project #{$project->id} ({$reference})", $project, [
            'company_id' => $company->id,
            'whatsapp' => '+' . $number,
            'idle_days' => $idleDays,
            'note' => $note,
        ], null, 'projects');

        return ['success' => true, 'url' => WhatsApp::link($number, $text)];
    }

    /**
     * Emails the company of each stalled project (bilingual EN/AR) asking for a progress update.
     * $projectIds null = every stalled project. Projects that are not stalled, were reminded in the
     * last PROJECT_REMINDER_COOLDOWN_HOURS, or whose company has no email are skipped.
     */
    public function remindStalledProjects(?array $projectIds = null, ?string $note = null): array
    {
        try {
            $note = trim((string) $note) ?: null;

            $projects = $this->adminProjectsQuery(['stalled' => 1])
                ->when($projectIds !== null, fn($q) => $q->whereIn('tbl_projects.id', array_map('intval', $projectIds)))
                ->with(['company', 'customer' => fn($q) => $q->withTrashed(), 'quote'])
                ->select('tbl_projects.*')
                ->selectRaw($this->projectLastActivitySql() . ' as last_activity_at')
                ->orderBy('tbl_projects.id')
                ->limit(self::PROJECT_REMINDER_BATCH_LIMIT)
                ->get();

            if ($projects->isEmpty()) {
                return [
                    'success' => false,
                    'message' => $projectIds !== null && count($projectIds) === 1
                        ? 'This project is not stalled any more, so no reminder was sent.'
                        : 'There are no stalled projects to remind.',
                ];
            }

            $sent = 0;
            $skipped = ['cooldown' => 0, 'no_email' => 0];
            $cooldownUntil = null;

            foreach ($projects as $project) {
                if ($remindedAt = $this->getProjectRemindedAt($project->id)) {
                    $skipped['cooldown']++;
                    $cooldownUntil = $remindedAt->copy()->addHours(self::PROJECT_REMINDER_COOLDOWN_HOURS);
                    continue;
                }

                $company = $project->company;

                if (!$company || blank($company->email)) {
                    $skipped['no_email']++;
                    continue;
                }

                $lastActivity = Carbon::parse($project->last_activity_at);
                $reference = OfferWithdrawal::reference((int) $project->quote_id);

                Mail::mailer('offer')->to($company->email)->queue(new CompanyProjectStalledMail([
                    'companyName' => $company->name,
                    'projectId' => $project->id,
                    'reference' => $reference,
                    'quoteName' => $project->quote?->quote_name,
                    'customerName' => $project->customer?->full_name ?: $project->customer?->username,
                    'status' => $project->status,
                    'progress' => max(0, min(100, (int) $project->progress_percent)),
                    'idleDays' => (int) $lastActivity->diffInDays(now()),
                    'lastActivity' => $lastActivity->format('M d, Y'),
                    'note' => $note,
                    'actionUrl' => route('company.projects.show', $project->id),
                ]));

                Cache::put("project-reminded:{$project->id}", now()->toIso8601String(), now()->addHours(self::PROJECT_REMINDER_COOLDOWN_HOURS));

                ActivityLogger::log('nudged', "Admin emailed {$company->name} about stalled project #{$project->id} ({$reference})", $project, [
                    'company_id' => $company->id,
                    'idle_days' => (int) $lastActivity->diffInDays(now()),
                    'note' => $note,
                ], null, 'projects');

                $sent++;
            }

            $skippedText = collect([
                $skipped['cooldown'] ? $skipped['cooldown'] . ' already reminded in the last ' . self::PROJECT_REMINDER_COOLDOWN_HOURS . ' hours' : null,
                $skipped['no_email'] ? $skipped['no_email'] . ' with no company email' : null,
            ])->filter()->implode(', ');

            if ($sent === 0) {
                $message = $projects->count() === 1 && $skipped['cooldown']
                    ? 'The company was already reminded. You can email it again after ' . $cooldownUntil->format('M d, H:i') . '.'
                    : ($projects->count() === 1 ? 'The company has no email address.' : 'No reminder sent: ' . $skippedText . '.');

                return ['success' => false, 'message' => $message];
            }

            return [
                'success' => true,
                'message' => "Reminder emailed to {$sent} " . Str::plural('company', $sent) . '.'
                    . ($skippedText ? " Skipped: {$skippedText}." : ''),
            ];
        } catch (Throwable $e) {
            report($e);

            return ['success' => false, 'message' => 'Unable to send the reminders. Please try again.'];
        }
    }

    /** Hours before the same request can be nudged again. */
    public const NUDGE_COOLDOWN_HOURS = 12;

    /** Companies that can receive requests: approved, active and verified. */
    public function getAssignableCompanies()
    {
        return SolarCompany::query()
            ->where('status', 'approved')
            ->where('is_active', true)
            ->where('is_verified', true)
            ->orderBy('name')
            ->get(['id', 'name', 'city']);
    }

    /** When this request was last nudged (null if never or the cooldown has passed). */
    public function getQuoteNudgedAt(int $quoteId): ?Carbon
    {
        $at = Cache::get("quote-nudged:{$quoteId}");

        return $at ? Carbon::parse($at) : null;
    }

    /**
     * Close a spam or dead request. Only open (pending) requests can be cancelled;
     * waiting offers are withdrawn so companies stop seeing it as active.
     */
    /**
     * Sets one offer's SunXFinder commission: back to the company's rate, a custom percentage,
     * or a fixed amount. Works on accepted offers too, for deals agreed separately.
     */
    public function updateOfferCommission(int $quoteId, int $offerId, array $data): array
    {
        try {
            $offer = CompanyQuotation::query()
                ->with('company:id,name,commission_rate')
                ->where('quote_id', $quoteId)
                ->find($offerId);

            if (!$offer) {
                return ['success' => false, 'message' => 'Offer not found on this request.'];
            }

            $type = $data['commission_type'];
            $price = (float) $offer->price;

            if ($type === CompanyQuotation::COMMISSION_FIXED && (float) $data['commission_fixed'] > $price) {
                return ['success' => false, 'message' => 'The commission cannot be more than the offer price ('
                    . $offer->currency . ' ' . number_format($price, 2) . ').'];
            }

            $before = $offer->currency . ' ' . number_format((float) $offer->commission_amount, 2)
                . ' (' . $offer->commissionRateLabel() . '%, ' . ($offer->commission_type ?: 'company') . ')';

            $offer->commission_type = $type;
            if ($type === CompanyQuotation::COMMISSION_PERCENT) {
                $offer->commission_rate = round((float) $data['commission_percent'], 2);
            } elseif ($type === CompanyQuotation::COMMISSION_FIXED) {
                $offer->commission_amount = round((float) $data['commission_fixed'], 2);
            }

            $offer->applyCommission((float) ($offer->company?->commission_rate ?? 0));
            $offer->save();

            $after = $offer->currency . ' ' . number_format((float) $offer->commission_amount, 2)
                . ' (' . $offer->commissionRateLabel() . '%, ' . $type . ')';
            $reference = '#Q-' . str_pad((string) $quoteId, 5, '0', STR_PAD_LEFT);

            ActivityLogger::log('updated', "Admin changed the SunXFinder commission on {$reference} for "
                . ($offer->company?->name ?? "company #{$offer->company_id}") . ": {$before} → {$after}", $offer);

            return [
                'success' => true,
                'message' => 'Commission saved: ' . $after . '.',
            ];
        } catch (Throwable $e) {
            report($e);

            return ['success' => false, 'message' => 'Unable to save the commission. Please try again.'];
        }
    }

    public function cancelQuoteRequest(int $id, string $reason, bool $notifyCustomer): array
    {
        try {
            $quote = Quote::find($id);

            if (!$quote) {
                return ['success' => false, 'message' => 'Quote request not found.'];
            }

            if ($quote->status !== 'pending') {
                return ['success' => false, 'message' => 'Only open requests (no accepted offer yet) can be cancelled.'];
            }

            $withdrawn = DB::transaction(function () use ($quote) {
                $quote->status = 'cancelled';
                $quote->save();

                return CompanyQuotation::query()
                    ->where('quote_id', $quote->id)
                    ->where('status', 'submitted')
                    ->update(['status' => 'withdrawn', 'updated_at' => now()]);
            });

            $reference = '#Q-' . str_pad((string) $quote->id, 5, '0', STR_PAD_LEFT);

            ActivityLogger::log('cancelled', "Admin cancelled quote request {$reference}: {$reason}", $quote, [
                'reason' => $reason,
                'offers_withdrawn' => $withdrawn,
                'customer_notified' => $notifyCustomer,
            ], null, 'quotes');

            if ($notifyCustomer && $quote->customer_id) {
                app(Helper::class)->notifyCustomer((int) $quote->customer_id, 'request_cancelled', $reference, 'admin');
            }

            return [
                'success' => true,
                'message' => "Request {$reference} cancelled." . ($withdrawn ? " {$withdrawn} waiting " . Str::plural('offer', $withdrawn) . ' withdrawn.' : '')
                    . ($notifyCustomer ? ' The customer was notified.' : ''),
            ];
        } catch (Throwable $e) {
            report($e);

            return ['success' => false, 'message' => 'Unable to cancel the request. Please try again.'];
        }
    }

    /**
     * Send an open request to one company, or open it to all companies (null).
     * The chosen company gets an email that a customer is waiting.
     */
    public function reassignQuoteRequest(int $id, ?int $companyId): array
    {
        try {
            $quote = Quote::query()->with('project:id,quote_id')->find($id);

            if (!$quote) {
                return ['success' => false, 'message' => 'Quote request not found.'];
            }

            if ($quote->status !== 'pending' || $quote->project) {
                return ['success' => false, 'message' => 'Only open requests (no accepted offer yet) can be reassigned.'];
            }

            $company = null;

            if ($companyId) {
                $company = $this->getAssignableCompanies()->firstWhere('id', $companyId);

                if (!$company) {
                    return ['success' => false, 'message' => 'Choose an approved, active and verified company.'];
                }
            }

            if ((int) $quote->company_id === (int) $companyId) {
                return ['success' => false, 'message' => 'The request is already assigned that way.'];
            }

            $previous = $quote->company_id ? SolarCompany::query()->whereKey($quote->company_id)->value('name') : 'all companies';

            $quote->company_id = $companyId;
            $quote->save();

            $reference = '#Q-' . str_pad((string) $quote->id, 5, '0', STR_PAD_LEFT);
            $target = $company?->name ?? 'all companies';

            ActivityLogger::log('reassigned', "Admin reassigned quote request {$reference} from {$previous} to {$target}", $quote, [
                'from' => $previous,
                'to' => $target,
            ], null, 'quotes');

            $emailed = $company ? $this->emailCompaniesAboutQuote($quote, collect([$company->id])) : 0;

            return [
                'success' => true,
                'message' => "Request {$reference} is now " . ($company ? "sent to {$company->name}" : 'open to all companies') . '.'
                    . ($emailed ? " {$company->name} was emailed." : ''),
            ];
        } catch (Throwable $e) {
            report($e);

            return ['success' => false, 'message' => 'Unable to reassign the request. Please try again.'];
        }
    }

    /**
     * Email companies that have not sent an offer yet: the assigned company, or every
     * approved company when the request is open to all. Once per NUDGE_COOLDOWN_HOURS.
     */
    public function nudgeCompaniesForQuote(int $id): array
    {
        try {
            $quote = Quote::find($id);

            if (!$quote) {
                return ['success' => false, 'message' => 'Quote request not found.'];
            }

            if ($quote->status !== 'pending') {
                return ['success' => false, 'message' => 'Only open requests can be nudged.'];
            }

            if ($nudgedAt = $this->getQuoteNudgedAt($quote->id)) {
                return [
                    'success' => false,
                    'message' => 'Companies were already reminded ' . $nudgedAt->diffForHumans() . '. You can nudge again after '
                        . $nudgedAt->copy()->addHours(self::NUDGE_COOLDOWN_HOURS)->format('M d, H:i') . '.',
                ];
            }

            $alreadyOffered = CompanyQuotation::query()->where('quote_id', $quote->id)->pluck('company_id');

            $companyIds = $this->getAssignableCompanies()
                ->when($quote->company_id, fn($companies) => $companies->where('id', $quote->company_id))
                ->whereNotIn('id', $alreadyOffered)
                ->pluck('id');

            if ($companyIds->isEmpty()) {
                return ['success' => false, 'message' => 'No company to remind: every eligible company has already sent an offer.'];
            }

            $emailed = $this->emailCompaniesAboutQuote($quote, $companyIds);

            Cache::put("quote-nudged:{$quote->id}", now()->toIso8601String(), now()->addHours(self::NUDGE_COOLDOWN_HOURS));

            $reference = '#Q-' . str_pad((string) $quote->id, 5, '0', STR_PAD_LEFT);

            ActivityLogger::log('nudged', "Admin reminded {$emailed} " . Str::plural('company', $emailed) . " about quote request {$reference}", $quote, [
                'companies_emailed' => $emailed,
                'company_ids' => $companyIds->values()->all(),
            ], null, 'quotes');

            return [
                'success' => true,
                'message' => "Reminder emailed to {$emailed} " . Str::plural('company', $emailed) . '.',
            ];
        } catch (Throwable $e) {
            report($e);

            return ['success' => false, 'message' => 'Unable to send the reminders. Please try again.'];
        }
    }

    /** Queues a "customer is waiting for your offer" email per company with an email address. */
    private function emailCompaniesAboutQuote(Quote $quote, $companyIds): int
    {
        $customerCity = $quote->customer_id ? Customer::query()->whereKey($quote->customer_id)->value('city') : null;
        $reference = '#Q-' . str_pad((string) $quote->id, 5, '0', STR_PAD_LEFT);
        $sent = 0;

        $companies = SolarCompany::query()
            ->whereIn('id', $companyIds)
            ->whereNotNull('email')
            ->where('email', '!=', '')
            ->get(['id', 'name', 'email', 'phone']);

        foreach ($companies as $company) {
            Mail::mailer('offer')->to($company->email)->queue(new CompanyRequestWaitingMail([
                'companyName' => $company->name,
                'reference' => $reference,
                'quoteName' => $quote->quote_name,
                'city' => $customerCity,
                'dailyLoad' => $quote->daily_load,
                'peakLoad' => $quote->peak_load,
                'actionUrl' => route('company.quote-requests.show', $quote->id),
            ]));

            $sent++;
        }

        return $sent;
    }

    //Quote Requests End

    //Background Jobs Start

    /** Pending jobs this old mean the queue worker is probably not running. */
    public const STUCK_JOB_MINUTES = 10;

    public function getQueueOverview(): array
    {
        $oldestPending = DB::table('jobs')->whereNull('reserved_at')->min('available_at');

        return [
            'pending' => DB::table('jobs')->count(),
            'running' => DB::table('jobs')->whereNotNull('reserved_at')->count(),
            'oldest_pending_at' => $oldestPending ? Carbon::createFromTimestamp($oldestPending) : null,
            'stuck' => DB::table('jobs')
                ->whereNull('reserved_at')
                ->where('available_at', '<', now()->subMinutes(self::STUCK_JOB_MINUTES)->getTimestamp())
                ->count(),
            'failed' => DB::table('failed_jobs')->count(),
            'failed_today' => DB::table('failed_jobs')->where('failed_at', '>=', now()->startOfDay())->count(),
            'connection' => config('queue.default'),
        ];
    }

    /** Cache key the "notifications:send-scheduled" command stamps each minute it runs. */
    public const SCHEDULER_HEARTBEAT_KEY = 'notifications:scheduler-heartbeat';

    /** Automatic notification sends for Background jobs: health, today's counts and the run log. */
    public function getNotificationScheduleRuns(array $filters = []): array
    {
        $heartbeat = Cache::get(self::SCHEDULER_HEARTBEAT_KEY);
        $lastTick = $heartbeat ? Carbon::parse($heartbeat) : null;
        $activeSchedules = NotificationSchedule::query()->where('is_active', true)->count();
        $today = NotificationScheduleRun::query()->where('created_at', '>=', now()->startOfDay());

        $runs = NotificationScheduleRun::query()
            ->with('schedule:id,name,is_active,last_message_id,last_message_order,after_last')
            ->when(
                !empty($filters['run_status']),
                fn(Builder $q) => $q->where('status', $filters['run_status'])
            )
            ->latest('id')
            ->paginate(15, ['*'], 'runs_page')
            ->withQueryString();

        // Only the newest attempt of a schedule can be retried ("Send next message now").
        $latestIds = NotificationScheduleRun::query()
            ->whereIn('schedule_id', $runs->pluck('schedule_id')->unique())
            ->selectRaw('MAX(id) as id')
            ->groupBy('schedule_id')
            ->pluck('id')
            ->all();

        return [
            'runs' => $runs,
            'retryableIds' => $latestIds,
            'overview' => [
                'scheduler_last_run' => $lastTick,
                // The cron runs every minute; a few minutes of silence means it is not set up.
                'scheduler_down' => $activeSchedules > 0 && (!$lastTick || $lastTick->lt(now()->subMinutes(5))),
                'active_schedules' => $activeSchedules,
                'done_today' => (clone $today)->where('status', 'done')->count(),
                'partial_today' => (clone $today)->where('status', 'partial')->count(),
                'failed_today' => (clone $today)->where('status', 'failed')->count(),
                'failed_week' => NotificationScheduleRun::query()
                    ->where('status', 'failed')
                    ->where('created_at', '>=', now()->subDays(7))
                    ->count(),
            ],
        ];
    }

    public function stampSchedulerHeartbeat(): void
    {
        Cache::forever(self::SCHEDULER_HEARTBEAT_KEY, now()->toIso8601String());
    }

    public function getFailedJobs(array $filters = []): LengthAwarePaginator
    {
        $paginator = DB::table('failed_jobs')
            ->when(!empty($filters['search']), function ($query) use ($filters) {
                $search = trim($filters['search']);
                $query->where(fn($q) => $q->where('payload', 'like', "%{$search}%")->orWhere('exception', 'like', "%{$search}%"));
            })
            ->orderByDesc('failed_at')
            ->paginate(20)
            ->withQueryString();

        $paginator->getCollection()->transform(fn($job) => $this->describeFailedJob($job));

        return $paginator;
    }

    public function getFailedJob(string $uuid): ?object
    {
        $job = DB::table('failed_jobs')->where('uuid', $uuid)->first();

        return $job ? $this->describeFailedJob($job, true) : null;
    }

    public function retryFailedJobs(array|string $uuids): array
    {
        try {
            $ids = $uuids === 'all' ? ['all'] : (array) $uuids;
            $count = $uuids === 'all' ? DB::table('failed_jobs')->count() : DB::table('failed_jobs')->whereIn('uuid', $ids)->count();

            if ($count === 0) {
                return ['success' => false, 'message' => 'No failed jobs to retry.'];
            }

            Artisan::call('queue:retry', ['id' => $ids]);

            ActivityLogger::log('job_retried', "Admin retried {$count} failed background " . Str::plural('job', $count), null, [
                'jobs' => $ids,
            ], null, 'system');

            return [
                'success' => true,
                'message' => "{$count} " . Str::plural('job', $count) . ' sent back to the queue. They run as soon as the queue worker picks them up.',
            ];
        } catch (Throwable $e) {
            report($e);

            return ['success' => false, 'message' => 'Unable to retry: ' . $e->getMessage()];
        }
    }

    public function deleteFailedJobs(array|string $uuids): array
    {
        try {
            if ($uuids === 'all') {
                $count = DB::table('failed_jobs')->count();
                Artisan::call('queue:flush');
            } else {
                $count = 0;
                foreach ((array) $uuids as $uuid) {
                    $count += Artisan::call('queue:forget', ['id' => $uuid]) === 0 ? 1 : 0;
                }
            }

            ActivityLogger::log('job_deleted', "Admin deleted {$count} failed background " . Str::plural('job', $count), null, [
                'jobs' => $uuids,
            ], null, 'system');

            return ['success' => true, 'message' => "{$count} failed " . Str::plural('job', $count) . ' deleted.'];
        } catch (Throwable $e) {
            report($e);

            return ['success' => false, 'message' => 'Unable to delete: ' . $e->getMessage()];
        }
    }

    /** Readable name, target and short error for a failed_jobs row. */
    private function describeFailedJob(object $job, bool $withTrace = false): object
    {
        $payload = json_decode($job->payload, true) ?: [];
        $class = $payload['displayName'] ?? ($payload['data']['commandName'] ?? 'Unknown job');
        $command = (string) ($payload['data']['command'] ?? '');

        $labels = [
            \App\Jobs\SendCompanyOfferDecisionEmail::class => 'Offer accepted/rejected email to company',
            \App\Jobs\SendCustomerWelcomeEmail::class => 'Welcome email to customer',
            \App\Mail\ContactMessageMail::class => 'Website contact form email',
            \App\Mail\CompanyRequestWaitingMail::class => 'Request reminder email to company',
            \App\Mail\CompanyOfferDecisionMail::class => 'Offer decision email',
            \App\Mail\CustomerWelcomeMail::class => 'Welcome email',
        ];

        // Recipient for queued mail ("to" is serialized inside the command).
        preg_match('/"address";s:\d+:"([^"]+)"/', $command, $to);

        $exception = (string) $job->exception;
        $firstLine = Str::limit(trim(strtok($exception, "\n")), 300);

        return (object) [
            'id' => $job->id,
            'uuid' => $job->uuid,
            'queue' => $job->queue,
            'connection' => $job->connection,
            'class' => $class,
            'label' => $labels[$class] ?? Str::headline(class_basename($class)),
            'recipient' => $to[1] ?? null,
            'attempts' => $payload['attempts'] ?? null,
            'max_tries' => $payload['maxTries'] ?? null,
            'error' => $firstLine,
            'hint' => $this->failedJobHint($exception),
            'exception' => $withTrace ? $exception : null,
            'failed_at' => Carbon::parse($job->failed_at),
        ];
    }

    /** Plain-language cause for the errors seen most often. */
    private function failedJobHint(string $exception): ?string
    {
        return match (true) {
            str_contains($exception, '535') || str_contains($exception, 'Failed to authenticate on SMTP') =>
                'Wrong email username/password for this mailer. Check the MAIL_* values in .env, run "php artisan config:cache", then retry.',
            str_contains($exception, 'is not defined') && str_contains($exception, 'Mailer') =>
                'The server is using an old cached config. Run "php artisan config:cache" and "php artisan queue:restart", then retry.',
            str_contains($exception, 'Connection could not be established') || str_contains($exception, 'timed out') =>
                'The mail server could not be reached. Check MAIL_HOST / MAIL_PORT, or try again later.',
            str_contains($exception, 'NotRegistered') || str_contains($exception, 'Requested entity was not found') =>
                'The phone is no longer registered for push notifications (app uninstalled). Safe to delete.',
            str_contains($exception, 'ModelNotFoundException') =>
                'The record this job was about has been deleted. Safe to delete.',
            default => null,
        };
    }

    //Background Jobs End

    //Notifications Start

    /** Push delivery counts of the last publishNotification() call (read by automatic notifications). */
    private array $lastPushReport = ['devices' => 0, 'delivered' => 0, 'failed' => 0];

    public function publishNotification(array $data): Notification
    {
        $startedAt = microtime(true);
        $this->lastPushReport = ['devices' => 0, 'delivered' => 0, 'failed' => 0];

        $context = [
            'sender_type' => $data['sender_type'] ?? 'admin',
            'audience_type' => $data['audience_type'] ?? 'selected',
        ];

        Log::info('SunXFinder notification: process started', $context);

        try {
            $result = (new Notification())
                ->getConnection()
                ->transaction(function () use ($data, $context) {
                    Log::info('SunXFinder notification: transaction started', $context);

                    $senderType = $data['sender_type'] ?? 'admin';
                    $senderId = $data['sender_id'] ?? null;
                    $audienceType = $data['audience_type'] ?? 'selected';

                    if ($senderType === 'company' && $audienceType === 'all') {
                        Log::warning(
                            'SunXFinder notification: company broadcast rejected',
                            $context
                        );

                        throw ValidationException::withMessages([
                            'audience_type' =>
                                'Companies cannot broadcast to all customers.',
                        ]);
                    }

                    Log::info('SunXFinder notification: resolving recipients', [
                        ...$context,
                        'provided_customer_count' =>
                            count($data['customer_ids'] ?? []),
                    ]);

                    $customerIds = match ($audienceType) {
                        'all' => Customer::query()
                            ->whereHas('deviceTokens')
                            ->pluck('id')
                            ->map(fn($id) => (int) $id)
                            ->all(),
                        'city' => Customer::query()
                            ->whereHas('deviceTokens')
                            ->where('city', $data['audience_city'] ?? '')
                            ->pluck('id')
                            ->map(fn($id) => (int) $id)
                            ->all(),
                        default => array_values(array_unique(
                            array_map('intval', $data['customer_ids'] ?? [])
                        )),
                    };

                    Log::info('SunXFinder notification: recipients resolved', [
                        ...$context,
                        'customer_count' => count($customerIds),
                    ]);

                    if (empty($customerIds)) {
                        Log::warning(
                            'SunXFinder notification: no recipients selected',
                            $context
                        );

                        throw ValidationException::withMessages([
                            'customer_ids' => $audienceType === 'city'
                                ? 'No app customers live in ' . ($data['audience_city'] ?? 'this city') . ' yet.'
                                : 'Select at least one customer.',
                        ]);
                    }

                    // Sponsored campaigns skip customers who switched them off in the app.
                    if (!empty($data['is_sponsored'])) {
                        $customerIds = Customer::query()
                            ->whereIn('id', $customerIds)
                            ->where('sponsored_push_enabled', true)
                            ->pluck('id')
                            ->map(fn($id) => (int) $id)
                            ->all();

                        if (empty($customerIds)) {
                            throw ValidationException::withMessages([
                                'customer_ids' => 'All selected customers have switched off sponsored notifications.',
                            ]);
                        }
                    }

                    $existingIds = Customer::query()
                        ->whereIn('id', $customerIds)
                        ->pluck('id')
                        ->map(fn($id) => (int) $id)
                        ->all();

                    if (count($existingIds) !== count($customerIds)) {
                        Log::warning(
                            'SunXFinder notification: invalid customer IDs',
                            [
                                ...$context,
                                'requested_count' => count($customerIds),
                                'valid_count' => count($existingIds),
                            ]
                        );

                        throw ValidationException::withMessages([
                            'customer_ids' =>
                                'One or more selected customers are invalid.',
                        ]);
                    }

                    Log::info('SunXFinder notification: creating notification');

                    // Campaign extras (image, link, company, offer) are optional.
                    $campaignFields = array_intersect_key($data, array_flip([
                        'format', 'image_path', 'image_width', 'image_height',
                        'link_url', 'link_label_en', 'link_label_ar', 'company_id',
                        'offer_title_en', 'offer_title_ar', 'offer_price', 'offer_old_price',
                        'offer_currency', 'offer_expires_at', 'audience_city', 'package_offer_id',
                        'notification_schedule_id',
                    ]));

                    $notification = Notification::create([
                        'is_sponsored' => !empty($data['is_sponsored']),
                        'sender_type' => $senderType,
                        'sender_id' => $senderId,
                        'type' => $data['type'],
                        'title_en' => $data['title_en'],
                        'title_ar' => $data['title_ar'] ?? null,
                        'message_en' => $data['message_en'],
                        'message_ar' => $data['message_ar'] ?? null,
                        'audience_type' => $audienceType,
                        'status' => 'published',
                        'published_at' => now(),
                    ] + $campaignFields);

                    Log::info(
                        'SunXFinder notification: notification created',
                        [
                            'notification_id' => $notification->id,
                            ...$context,
                        ]
                    );

                    $now = now();
                    $insertedCount = 0;

                    foreach (array_chunk($customerIds, 500) as $chunk) {
                        $rows = array_map(
                            fn($customerId) => [
                                'notification_id' => $notification->id,
                                'customer_id' => $customerId,
                                'read_at' => null,
                                'created_at' => $now,
                                'updated_at' => $now,
                            ],
                            $chunk
                        );

                        CustomerNotification::insert($rows);
                        $insertedCount += count($rows);
                    }

                    Log::info(
                        'SunXFinder notification: recipient records inserted',
                        [
                            'notification_id' => $notification->id,
                            'recipient_count' => $insertedCount,
                        ]
                    );

                    return [
                        'notification' => $notification,
                        'customerIds' => $customerIds,
                    ];
                });

            Log::info('SunXFinder notification: transaction committed', [
                'notification_id' => $result['notification']->id,
                'customer_count' => count($result['customerIds']),
            ]);
        } catch (Throwable $e) {
            Log::error('SunXFinder notification: database/process failure', [
                ...$context,
                'exception_class' => get_class($e),
                'error' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            throw $e;
        }

        $notification = $result['notification'];
        $customerIds = $result['customerIds'];

        Log::info('SunXFinder notification: looking up device tokens', [
            'notification_id' => $notification->id,
            'customer_count' => count($customerIds),
        ]);

        try {
            $devices = CustomerDeviceToken::query()
                ->whereIn('customer_id', $customerIds)
                ->get([
                    'id',
                    'customer_id',
                    'fcm_token',
                    'lang',
                    'platform',
                ]);

            Log::info('SunXFinder notification: device tokens loaded', [
                'notification_id' => $notification->id,
                'device_count' => $devices->count(),
                'customer_count_with_devices' =>
                    $devices->pluck('customer_id')->unique()->count(),
            ]);
        } catch (Throwable $e) {
            Log::error('SunXFinder notification: device lookup failed', [
                'notification_id' => $notification->id,
                'exception_class' => get_class($e),
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }

        if ($devices->isEmpty()) {
            Log::warning('SunXFinder notification: no device tokens found', [
                'notification_id' => $notification->id,
                'customer_count' => count($customerIds),
            ]);

            return $notification;
        }

        try {
            Log::info('SunXFinder notification: initializing Firebase messaging', [
                'notification_id' => $notification->id,
            ]);

            $messaging = app(Messaging::class);

            Log::info('SunXFinder notification: Firebase messaging initialized', [
                'notification_id' => $notification->id,
            ]);
        } catch (Throwable $e) {
            Log::critical('SunXFinder notification: Firebase initialization failed', [
                'notification_id' => $notification->id,
                'exception_class' => get_class($e),
                'error' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            throw $e;
        }

        $successCount = 0;
        $failureCount = 0;
        $helper = app(Helper::class);
        $imageUrl = $notification->imageUrl();

        // One multicast per language and per 500 devices (the FCM limit), instead of
        // one HTTP call per device: a broadcast to thousands of devices stays fast.
        $devicesByLang = $devices->groupBy(
            fn($device) => strtolower((string) $device->lang) === 'ar' ? 'ar' : 'en'
        );

        foreach ($devicesByLang as $lang => $langDevices) {
            $title = $lang === 'ar'
                ? ($notification->title_ar ?: $notification->title_en)
                : $notification->title_en;

            $message = $lang === 'ar'
                ? ($notification->message_ar ?: $notification->message_en)
                : $notification->message_en;

            // Pushes are plain text: rich (HTML) messages show in full inside the app.
            $body = Str::limit($helper->plainText($message), 230);

            $data = array_filter([
                'notification_id' => (string) $notification->id,
                'type' => (string) $notification->type,
                'lang' => $lang,
                'image_url' => (string) $imageUrl,
                'link_url' => (string) $notification->link_url,
                'company_id' => $notification->company_id ? (string) $notification->company_id : '',
                // Open the package offer screen on tap.
                'package_offer_id' => $notification->package_offer_id ? (string) $notification->package_offer_id : '',
            ], fn($value) => $value !== '');

            $pushMessage = Helper::withNotificationSound(CloudMessage::new())
                ->withNotification(FcmNotification::create($title, $body, $imageUrl))
                ->withData($data);

            foreach ($langDevices->pluck('fcm_token')->unique()->chunk(500) as $tokens) {
                try {
                    $report = $messaging->sendMulticast($pushMessage, $tokens->values()->all());

                    $successCount += $report->successes()->count();
                    $failureCount += $report->failures()->count();
                } catch (Throwable $e) {
                    $failureCount += $tokens->count();

                    Log::error('SunXFinder notification: push batch failed', [
                        'notification_id' => $notification->id,
                        'lang' => $lang,
                        'device_count' => $tokens->count(),
                        'exception_class' => get_class($e),
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        Log::info('SunXFinder notification: delivery process completed', [
            'notification_id' => $notification->id,
            'device_count' => $devices->count(),
            'firebase_accepted_count' => $successCount,
            'failed_count' => $failureCount,
            'duration_ms' => round((microtime(true) - $startedAt) * 1000),
        ]);

        $this->lastPushReport = [
            'devices' => $devices->pluck('fcm_token')->unique()->count(),
            'delivered' => $successCount,
            'failed' => $failureCount,
        ];

        return $notification;
    }


    // Automatic notifications Start

    public function getNotificationSchedules(): array
    {
        $schedules = NotificationSchedule::query()
            ->withCount([
                'messages',
                'messages as active_messages_count' => fn($query) => $query->where('is_active', true),
            ])
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get();

        return [
            'schedules' => $schedules,
            'metrics' => [
                'total' => $schedules->count(),
                'active' => $schedules->where('is_active', true)->count(),
                'sent' => (int) $schedules->sum('sent_count'),
                'messages' => (int) $schedules->sum('messages_count'),
            ],
        ];
    }

    /** Schedule (null for a new one), its messages, recent sends and the city list. */
    public function getNotificationScheduleFormData(?int $id = null): array
    {
        $schedule = null;

        if ($id !== null) {
            $schedule = NotificationSchedule::with('messages')->find($id);

            if (!$schedule) {
                return ['success' => false, 'message' => 'Schedule not found.'];
            }
        }

        $cities = Customer::query()
            ->whereHas('deviceTokens')
            ->whereNotNull('city')
            ->where('city', '<>', '')
            ->selectRaw('TRIM(city) as city, COUNT(*) as total')
            ->groupByRaw('TRIM(city)')
            ->orderBy('city')
            ->pluck('total', 'city');

        return [
            'success' => true,
            'schedule' => $schedule,
            'messages' => $schedule?->messages ?? collect(),
            'nextMessage' => $schedule?->nextMessage(),
            'recentSends' => $schedule
                ? $schedule->notifications()->withCount('recipients')->latest('published_at')->limit(10)->get()
                : collect(),
            'cities' => $cities,
            'appCustomerCount' => Customer::query()->whereHas('deviceTokens')->count(),
        ];
    }

    /** Creates or updates a schedule and its messages; messages keep the order they were posted in. */
    public function saveNotificationSchedule(array $data, ?int $id = null): array
    {
        $schedule = $id !== null ? NotificationSchedule::find($id) : new NotificationSchedule();

        if (!$schedule) {
            return ['success' => false, 'message' => 'Schedule not found.'];
        }

        // Saturday-first order, so the stored list reads like the form.
        $days = array_values(array_filter(
            array_keys(NotificationSchedule::WEEKDAYS),
            fn($day) => in_array($day, array_map('intval', $data['days']), true)
        ));

        DB::transaction(function () use ($schedule, $data, $days) {
            $schedule->fill([
                'name' => $data['name'],
                'is_active' => (bool) ($data['is_active'] ?? false),
                'days' => $days,
                'every_days' => (int) $data['every_days'],
                'send_time' => $data['send_time'],
                'timezone' => $data['timezone'],
                'starts_on' => $data['starts_on'] ?? null,
                'ends_on' => $data['ends_on'] ?? null,
                'notification_type' => $data['notification_type'],
                'audience_type' => $data['audience_type'],
                'audience_city' => $data['audience_type'] === 'city' ? trim((string) $data['audience_city']) : null,
                'after_last' => $data['after_last'],
            ])->save();

            $existing = $schedule->messages()->get()->keyBy('id');
            $keptIds = [];

            foreach (array_values($data['messages']) as $index => $row) {
                $values = [
                    'sort_order' => $index + 1,
                    'is_active' => (bool) ($row['is_active'] ?? false),
                    'title_en' => trim($row['title_en']),
                    'title_ar' => filled($row['title_ar'] ?? null) ? trim($row['title_ar']) : null,
                    'message_en' => trim($row['message_en']),
                    'message_ar' => filled($row['message_ar'] ?? null) ? trim($row['message_ar']) : null,
                ];

                $message = !empty($row['id']) ? $existing->get((int) $row['id']) : null;

                if ($message) {
                    $message->fill($values)->save();
                } else {
                    $message = $schedule->messages()->create($values);
                }

                $keptIds[] = (int) $message->id;
            }

            $existing->except($keptIds)->each->delete();

            // Messages were renumbered: keep the progress pointing at the same message.
            $lastId = (int) $schedule->last_message_id;
            if ($lastId && in_array($lastId, $keptIds, true)) {
                NotificationSchedule::whereKey($schedule->id)->update([
                    'last_message_order' => array_search($lastId, $keptIds, true) + 1,
                ]);
            }
        });

        return [
            'success' => true,
            'message' => $id !== null ? 'Schedule saved.' : 'Schedule created.',
            'id' => $schedule->id,
        ];
    }

    public function toggleNotificationSchedule(int $id): array
    {
        $schedule = NotificationSchedule::find($id);

        if (!$schedule) {
            return ['success' => false, 'message' => 'Schedule not found.'];
        }

        $schedule->is_active = !$schedule->is_active;
        $schedule->save();

        return [
            'success' => true,
            'message' => $schedule->is_active
                ? 'Schedule turned on. The next message goes out on the next chosen day.'
                : 'Schedule paused. No more messages will be sent until you turn it on.',
        ];
    }

    /** Starts the schedule again from the first message (keeps the history). */
    public function resetNotificationSchedule(int $id): array
    {
        if (!NotificationSchedule::whereKey($id)->exists()) {
            return ['success' => false, 'message' => 'Schedule not found.'];
        }

        NotificationSchedule::whereKey($id)->update([
            'last_message_id' => null,
            'last_message_order' => null,
            'last_sent_on' => null,
            'last_run_on' => null,
            'last_error' => null,
        ]);

        return ['success' => true, 'message' => 'Schedule restarted. The first message goes out on the next chosen day.'];
    }

    public function deleteNotificationSchedule(int $id): array
    {
        $schedule = NotificationSchedule::find($id);

        if (!$schedule) {
            return ['success' => false, 'message' => 'Schedule not found.'];
        }

        DB::transaction(function () use ($schedule) {
            $schedule->messages()->get()->each->delete();
            $schedule->delete();
        });

        // Notifications already sent stay in the history and in the customers' app.
        return ['success' => true, 'message' => 'Schedule deleted. Notifications already sent are kept.'];
    }

    /** "Send next message now" from the admin: counts as today's send. */
    public function sendNotificationScheduleNow(int $id): array
    {
        $schedule = NotificationSchedule::find($id);

        if (!$schedule) {
            return ['success' => false, 'message' => 'Schedule not found.'];
        }

        $today = $schedule->localNow()->toDateString();
        NotificationSchedule::whereKey($id)->update(['last_run_on' => $today]);

        return $this->sendScheduledMessage($schedule->fresh(), $today, 'manual');
    }

    /**
     * Sends every schedule that is due now. Run every minute by "notifications:send-scheduled".
     * Each schedule is tried at most once per local day: the day is claimed with a conditional
     * update first, so two overlapping runs cannot send the same message twice.
     */
    public function runDueNotificationSchedules(): array
    {
        $summary = ['due' => 0, 'sent' => 0, 'failed' => 0, 'messages' => []];

        $schedules = NotificationSchedule::query()->where('is_active', true)->get();

        foreach ($schedules as $schedule) {
            if (!$schedule->isDueAt()) {
                continue;
            }

            $today = $schedule->localNow()->toDateString();

            $claimed = NotificationSchedule::query()
                ->whereKey($schedule->id)
                ->where(fn($query) => $query->whereNull('last_run_on')->orWhere('last_run_on', '<>', $today))
                ->update(['last_run_on' => $today]);

            if (!$claimed) {
                continue;
            }

            $summary['due']++;
            $result = $this->sendScheduledMessage($schedule->fresh(), $today);
            $summary[$result['success'] ? 'sent' : 'failed']++;
            $summary['messages'][] = $schedule->name . ': ' . $result['message'];
        }

        return $summary;
    }

    private function sendScheduledMessage(NotificationSchedule $schedule, string $today, string $trigger = 'auto'): array
    {
        $startedAt = microtime(true);
        $message = $schedule->nextMessage();

        // Every attempt is logged for Admin → Background jobs.
        $logRun = fn(string $status, array $values = []) => NotificationScheduleRun::create([
            'schedule_id' => $schedule->id,
            'schedule_name' => Str::limit($schedule->name, 145),
            'message_id' => $message?->id,
            'message_order' => $message?->sort_order,
            'message_title' => $message ? Str::limit($message->title_en, 175) : null,
            'trigger' => $trigger,
            'status' => $status,
            'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
        ] + $values);

        if (!$message) {
            NotificationSchedule::whereKey($schedule->id)->update([
                'is_active' => false,
                'last_error' => 'No message left to send.',
            ]);

            $logRun('failed', ['error' => 'No message left to send.']);

            return ['success' => false, 'message' => 'No message left to send. Restart the schedule or add messages.'];
        }

        try {
            $notification = $this->publishNotification([
                'sender_type' => 'admin',
                'sender_id' => null,
                'type' => $schedule->notification_type,
                'audience_type' => $schedule->audience_type,
                'audience_city' => $schedule->audience_city,
                'title_en' => $message->title_en,
                'title_ar' => $message->title_ar,
                'message_en' => $message->message_en,
                'message_ar' => $message->message_ar,
                'notification_schedule_id' => $schedule->id,
            ]);
        } catch (ValidationException $e) {
            $error = collect($e->errors())->flatten()->first() ?: 'The notification could not be sent.';
        } catch (Throwable $e) {
            Log::error('SunXFinder automatic notification: send failed', [
                'schedule_id' => $schedule->id,
                'message_id' => $message->id,
                'exception_class' => get_class($e),
                'error' => $e->getMessage(),
            ]);

            $error = 'Sending failed: ' . $e->getMessage();
        }

        if (isset($error)) {
            NotificationSchedule::whereKey($schedule->id)->update(['last_error' => Str::limit($error, 250)]);
            $logRun('failed', ['error' => Str::limit($error, 250)]);

            return ['success' => false, 'message' => $error];
        }

        // The notification is saved (customers see it in the app inbox); the status is about the push.
        $push = $this->lastPushReport;
        [$status, $note] = match (true) {
            $push['devices'] === 0 => ['failed', 'Saved in the app inbox, but no device was found to push to.'],
            $push['delivered'] === 0 => ['failed', "Push not delivered to any of the {$push['devices']} devices. Check the Firebase settings and the log."],
            $push['failed'] > 0 => ['partial', "{$push['failed']} of {$push['devices']} devices not reached (usually old or uninstalled apps)."],
            default => ['done', null],
        };

        $logRun($status, [
            'notification_id' => $notification->id,
            'recipients' => $notification->recipients()->count(),
            'devices' => $push['devices'],
            'delivered' => $push['delivered'],
            'failed_devices' => $push['failed'],
            'error' => $note,
        ]);

        $now = now();

        NotificationSchedule::whereKey($schedule->id)->update([
            'last_message_id' => $message->id,
            'last_message_order' => $message->sort_order,
            'last_sent_on' => $today,
            'last_sent_at' => $now,
            'last_error' => null,
            'sent_count' => DB::raw('sent_count + 1'),
        ]);

        NotificationScheduleMessage::whereKey($message->id)->update([
            'last_sent_at' => $now,
            'sent_count' => DB::raw('sent_count + 1'),
        ]);

        // A "stop" schedule switches itself off after its last message.
        $fresh = $schedule->fresh();
        if ($fresh->after_last === 'stop' && !$fresh->nextMessage()) {
            NotificationSchedule::whereKey($schedule->id)->update(['is_active' => false]);
        }

        return [
            'success' => true,
            'message' => "Sent \"{$message->title_en}\" (message {$message->sort_order}).",
            'notification_id' => $notification->id,
        ];
    }

    // Automatic notifications End

    public function getNotifications(array $filters = []): array
    {
        $query = Notification::query()
            ->withCount('recipients')
            ->with(['senderCompany:id,name', 'senderAdmin:id,username', 'company:id,name'])
            ->when(
                !empty($filters['type']),
                fn(Builder $q) => $q->where('type', $filters['type'])
            )
            ->when(
                !empty($filters['status']),
                fn(Builder $q) => $q->where('status', $filters['status'])
            )
            ->when(!empty($filters['search']), function (Builder $q) use ($filters) {
                $search = $filters['search'];

                $q->where(function (Builder $subQuery) use ($search) {
                    $subQuery->where('title_en', 'like', "%{$search}%")
                        ->orWhere('title_ar', 'like', "%{$search}%")
                        ->orWhere('message_en', 'like', "%{$search}%")
                        ->orWhere('message_ar', 'like', "%{$search}%");
                });
            });

        $notifications = $query
            ->latest('created_at')
            ->paginate(15)
            ->withQueryString();

        $publishedCount = Notification::where('status', 'published')->count();
        $draftCount = Notification::where('status', 'draft')->count();

        $recipientCount = DB::table('tbl_customer_notifications')
            ->count();

        return [
            'notifications' => $notifications,
            'publishedCount' => $publishedCount,
            'draftCount' => $draftCount,
            'recipientCount' => $recipientCount,
        ];
    }

    /**
     * Soft-deletes a notification (admin or company sent) and its customer copies,
     * so it also disappears from the app and from unread counts.
     */
    public function deleteNotification(int $id): array
    {
        $notification = Notification::query()->find($id);

        if (!$notification) {
            return ['success' => false, 'message' => 'Notification not found.'];
        }

        try {
            DB::transaction(function () use ($notification) {
                app(Helper::class)->archiveItem($notification, 'notification', null, 'website');
                $customerNotifications = CustomerNotification::query()
                    ->where('notification_id', $notification->id)
                    ->get();

                foreach ($customerNotifications as $customerNotification) {
                    app(Helper::class)->archiveItem(
                        $customerNotification,
                        'customer_notification',
                        (int) $customerNotification->customer_id,
                        'website'
                    );
                }

                CustomerNotification::query()->where('notification_id', $notification->id)->delete();
                $notification->delete();
            });
        } catch (Throwable $e) {
            report($e);

            return ['success' => false, 'message' => 'Unable to delete the notification. Please try again.'];
        }

        return ['success' => true, 'message' => 'Notification deleted. Customers no longer see it in the app.'];
    }

    /**
     * Soft-deletes plain notifications older than Notification::AUTO_DELETE_DAYS, with their
     * customer rows, so they leave the history and the customers' inbox. Run daily by
     * "notifications:delete-old". Query-level deletes: no activity-log row per notification.
     */
    public function deleteOldNotifications(): int
    {
        $deleted = 0;

        Notification::query()->autoDeletable()->select('id')->chunkById(500, function ($rows) use (&$deleted) {
            $ids = $rows->pluck('id')->all();

            DB::transaction(function () use ($ids) {
                CustomerNotification::query()->whereIn('notification_id', $ids)->delete();
                Notification::query()->whereIn('id', $ids)->delete();
            });

            $deleted += count($ids);
        });

        if ($deleted > 0) {
            Log::info('SunXFinder notification: old notifications deleted', [
                'count' => $deleted,
                'older_than_days' => Notification::AUTO_DELETE_DAYS,
            ]);
        }

        return $deleted;
    }

    public function getNotificationFormData(): array
    {
        $customers = Customer::query()
            ->whereHas('deviceTokens')
            ->select('id', 'full_name', 'username', 'phone')
            ->orderBy('username')
            ->get();

        return [
            'customers' => $customers,
        ];
    }

    private const CAMPAIGN_IMAGE_DIR = 'main/images/notifications';

    /** Companies to feature, cities to target and app customers for the campaign composer. */
    public function getCampaignFormData(): array
    {
        $customers = Customer::query()
            ->whereHas('deviceTokens')
            ->select('id', 'full_name', 'username', 'phone', 'city')
            ->orderBy('full_name')
            ->get();

        $cities = $customers
            ->filter(fn($customer) => trim((string) $customer->city) !== '')
            ->groupBy(fn($customer) => trim($customer->city))
            ->map(fn($group) => $group->count())
            ->sortKeys();

        $companies = app(Helper::class)->visibleCompanies()
            ->select('id', 'name', 'city', 'logo_path')
            ->orderBy('name')
            ->get();

        // "Company offer" campaigns carry a package offer: one of the company's open offers,
        // or a new one built here from the company's products (same builder as the company panel).
        $companyIds = $companies->pluck('id')->all();
        $packageOffers = app(PackageOfferRepository::class);

        return [
            'customers' => $customers,
            'cities' => $cities,
            'companies' => $companies,
            'packageOffers' => $packageOffers->openOffers($companyIds),
            'products' => $packageOffers->productOptions($companyIds),
            'appCustomerCount' => $customers->count(),
        ];
    }

    /**
     * Rich campaign: stores the image, sanitizes HTML and sends it through the normal
     * notification pipeline (inbox rows + push in each device's language).
     */
    public function publishCampaign(array $data, ?\Illuminate\Http\UploadedFile $image, ?int $adminId): Notification
    {
        $helper = app(Helper::class);

        if (($data['format'] ?? 'text') === 'html') {
            $data['message_en'] = Helper::sanitizeRichText($data['message_en']);
            $data['message_ar'] = Helper::sanitizeRichText($data['message_ar'] ?? '') ?: null;

            if ($helper->plainText($data['message_en']) === '') {
                throw ValidationException::withMessages(['message_en' => 'The English message is empty after removing unsupported HTML.']);
            }
        }

        if (empty($data['has_link'])) {
            $data['link_url'] = $data['link_label_en'] = $data['link_label_ar'] = null;
        }

        // The offer price card exists only on "Company offer" campaigns, and always comes
        // from a package offer the customer can accept.
        foreach (['offer_title_en', 'offer_title_ar', 'offer_price', 'offer_old_price', 'offer_currency', 'offer_expires_at'] as $field) {
            $data[$field] = null;
        }
        if (($data['type'] ?? null) !== 'offer') {
            $data['package_offer_id'] = null;
        }

        $stored = null;
        if ($image) {
            $stored = Helper::storeOptimizedImage($image, self::CAMPAIGN_IMAGE_DIR, 1200, 88);
        }

        $packageOffer = null;
        $createdOffer = false;

        try {
            if (($data['type'] ?? null) === 'offer') {
                [$packageOffer, $createdOffer] = $this->campaignPackageOffer($data, $stored, $adminId);
                $data = array_replace($data, Notification::offerCardFields($packageOffer));
            }

            // The campaign image wins; without one, the offer's own image is used.
            if ($stored) {
                $data['image_path'] = $stored['path'];
                $data['image_width'] = $stored['width'];
                $data['image_height'] = $stored['height'];
            }

            $data['sender_type'] = 'admin';
            $data['sender_id'] = $adminId;

            $notification = $this->publishNotification($data);

            // Once customers hold a copy, the company can no longer edit the offer.
            if ($packageOffer && !$packageOffer->sent_at) {
                $packageOffer->update(['sent_at' => now()]);
            }

            return $notification;
        } catch (Throwable $e) {
            // Nothing was published: don't leave a new offer or the uploaded image behind.
            // (A push failure after the save keeps them, since the inbox item uses them.)
            if ($createdOffer && !Notification::withTrashed()->where('package_offer_id', $packageOffer->id)->exists()) {
                $packageOffer->forceDelete();
            }
            if ($stored && !Notification::withTrashed()->where('image_path', $stored['path'])->exists()) {
                \Illuminate\Support\Facades\File::delete(public_path($stored['path']));
            }

            throw $e;
        }
    }

    /**
     * The package offer behind a "Company offer" campaign: one of the company's open offers
     * (offer_source = existing), or a new one built from the campaign form (offer_source = new),
     * saved for the company with the campaign image.
     *
     * @return array{0: PackageOffer, 1: bool} the offer, and whether it was created here
     */
    private function campaignPackageOffer(array $data, ?array $storedImage, ?int $adminId): array
    {
        $companyId = (int) ($data['company_id'] ?? 0);

        if (($data['offer_source'] ?? 'existing') === 'new') {
            $offer = app(PackageOfferRepository::class)->save(
                $companyId,
                $data['package'] ?? [],
                null,
                null,
                'admin',
                $adminId,
                $storedImage
            );

            return [$offer, true];
        }

        $offer = PackageOffer::query()->find($data['package_offer_id'] ?? 0);

        if (!$offer || (int) $offer->company_id !== $companyId) {
            throw ValidationException::withMessages(['package_offer_id' => 'Choose an offer of the selected company, or build a new one.']);
        }

        if (!$offer->isOpen()) {
            throw ValidationException::withMessages(['package_offer_id' => 'This offer is closed or expired.']);
        }

        return [$offer, false];
    }


    public function getNotificationDetails(int $id): array
    {
        $notification = Notification::query()
            ->withCount('recipients')
            ->find($id);

        if (!$notification) {
            return [
                'success' => false,
                'message' => app()->getLocale() === 'ar'
                    ? 'الإشعار غير موجود.'
                    : 'Notification not found.',
            ];
        }

        $readCount = CustomerNotification::query()
            ->where('notification_id', $id)
            ->whereNotNull('read_at')
            ->count();

        $unreadCount = max(
            0,
            $notification->recipients_count - $readCount
        );

        $recipients = CustomerNotification::query()
            ->with([
                'customer:id,full_name,phone',
                'customer.deviceTokens:id,customer_id,lang,platform,is_active',
            ])
            ->where('notification_id', $id)
            ->latest('created_at')
            ->paginate(20)
            ->withQueryString();

        return [
            'success' => true,
            'notification' => $notification,
            'readCount' => $readCount,
            'unreadCount' => $unreadCount,
            'recipients' => $recipients,
        ];
    }


    //Notifications End

    //Ad Sales Start

    public function getAdSales(array $filters = []): LengthAwarePaginator
    {
        $sales = AdSale::query()
            ->with(['company:id,name', 'slider', 'carousel'])
            ->when(!empty($filters['status']), fn($q) => $q->where('status', $filters['status']))
            ->when(!empty($filters['product']), fn($q) => $q->where('product', $filters['product']))
            ->when(!empty($filters['company_id']), fn($q) => $q->where('company_id', (int) $filters['company_id']))
            ->when(!empty($filters['ending']), fn($q) => $q->endingSoon())
            ->latest('id')
            ->paginate(20)
            ->withQueryString();

        $sales->getCollection()->each(function (AdSale $sale) {
            $sale->setAttribute('results', AdTracker::saleTotals($sale));
        });

        return $sales;
    }

    public function getAdSaleMetrics(): array
    {
        $paid = AdSale::query()->where('status', 'paid')->where('paid_at', '>=', now()->startOfMonth());

        return [
            'requested' => AdSale::query()->where('status', 'requested')->count(),
            'awaiting_payment' => AdSale::query()->where('status', 'awaiting_payment')->count(),
            'ending_soon' => AdSale::query()->endingSoon()->count(),
            'paid_this_month' => (clone $paid)->groupBy('currency')->selectRaw('currency, SUM(amount) as total')->pluck('total', 'currency')->all(),
        ];
    }

    public function getAdSaleFormData(): array
    {
        return [
            'companies' => SolarCompany::query()->orderBy('name')->get(['id', 'name']),
            'sliders' => AppSlider::query()->orderBy('name')->get(['id', 'name', 'company_id']),
            'carousels' => CompanyCarousel::query()->with('company:id,name')->get(['id', 'company_id', 'platform']),
        ];
    }

    public function findAdSale(int $id): ?AdSale
    {
        return AdSale::find($id);
    }

    public function saveAdSale(array $data, ?int $id, ?int $adminId): array
    {
        try {
            $sale = $id ? AdSale::find($id) : new AdSale(['created_by' => $adminId]);

            if (!$sale) {
                return ['success' => false, 'message' => 'Ad sale not found.'];
            }

            // Results follow the links, so a sale must not count another company's ad.
            if ($mismatch = $this->adSaleCompanyMismatch($data)) {
                return ['success' => false, 'message' => $mismatch];
            }

            // The date money arrived stays fixed once set.
            $data['paid_at'] = $data['status'] === 'paid' ? ($sale->paid_at ?? now()) : null;
            $sale->created_by ??= $adminId;
            $sale->fill($data)->save();

            return ['success' => true, 'message' => 'Ad sale saved.'];
        } catch (Throwable $e) {
            report($e);

            return ['success' => false, 'message' => 'Unable to save the ad sale. Please try again.'];
        }
    }

    private function adSaleCompanyMismatch(array $data): ?string
    {
        $companyId = (int) ($data['company_id'] ?? 0);

        if (!$companyId) {
            return null;
        }

        $sliderCompany = !empty($data['app_slider_id']) ? AppSlider::query()->whereKey($data['app_slider_id'])->value('company_id') : null;
        $carouselCompany = !empty($data['company_carousel_id']) ? CompanyCarousel::query()->whereKey($data['company_carousel_id'])->value('company_id') : null;

        return match (true) {
            $sliderCompany !== null && (int) $sliderCompany !== $companyId => 'This slide belongs to a different company.',
            $carouselCompany !== null && (int) $carouselCompany !== $companyId => 'This carousel entry belongs to a different company.',
            default => null,
        };
    }

    public function deleteAdSale(int $id): array
    {
        try {
            $sale = AdSale::find($id);

            if (!$sale) {
                return ['success' => false, 'message' => 'Ad sale not found.'];
            }

            app(Helper::class)->archiveItem($sale, 'ad_sale', null, 'website');
            $sale->delete();

            return ['success' => true, 'message' => 'Ad sale deleted. A copy is kept in Archives.'];
        } catch (Throwable $e) {
            report($e);

            return ['success' => false, 'message' => 'Unable to delete the ad sale. Please try again.'];
        }
    }

    public function getAdReport(string $month): array
    {
        $from = Carbon::createFromFormat('!Y-m', $month)->startOfMonth();
        $to = $from->copy()->endOfMonth();
        $totals = AdTracker::totals($from, $to);

        $sliders = AppSlider::withTrashed()->with('company:id,name')
            ->whereIn('id', $this->adIdsOfType($totals, 'slider'))->get()->keyBy('id');
        $carousels = CompanyCarousel::withTrashed()->with('company:id,name')
            ->whereIn('id', $this->adIdsOfType($totals, 'carousel'))->get()->keyBy('id');

        $rows = collect($totals)->map(function (array $stats, string $key) use ($sliders, $carousels) {
            [$type, $id] = explode(':', $key);
            $ad = $type === 'slider' ? $sliders->get((int) $id) : $carousels->get((int) $id);

            return $stats + [
                'type' => $type === 'slider' ? 'Slider' : 'Carousel',
                'name' => $type === 'slider' ? ($ad?->name ?? "Slide #{$id}") : ($ad?->company?->name ?? "Carousel #{$id}"),
                'company' => $ad?->company?->name ?? '—',
                'rate' => AdTracker::rate($stats['views'], $stats['clicks']),
            ];
        })->sortByDesc('views')->values();

        return [
            'month' => $month,
            'from' => $from,
            'rows' => $rows,
            'totalViews' => $rows->sum('views'),
            'totalClicks' => $rows->sum('clicks'),
            'appViews' => $rows->sum('app_views'),
            'websiteViews' => $rows->sum('website_views'),
            'revenue' => AdSale::query()
                ->where('status', 'paid')
                ->whereBetween('paid_at', [$from, $to])
                ->groupBy('currency')
                ->selectRaw('currency, SUM(amount) as total')
                ->pluck('total', 'currency')
                ->all(),
        ];
    }

    private function adIdsOfType(array $totals, string $type): array
    {
        $ids = [];

        foreach (array_keys($totals) as $key) {
            if (str_starts_with($key, $type . ':')) {
                $ids[] = (int) substr($key, strlen($type) + 1);
            }
        }

        return $ids;
    }

    //Ad Sales End

    //Ratings Start

    public function getRatings(array $filters = []): LengthAwarePaginator
    {
        return Rating::query()
            ->with([
                'customer:id,full_name,username,city',
                'company:id,name,city',
                'quote:id,quote_name',
            ])
            ->withCount('answers')
            ->when(!empty($filters['company_id']), fn($q) => $q->where('company_id', (int) $filters['company_id']))
            ->when(!empty($filters['stars']), fn($q) => $q->where('stars', (int) $filters['stars']))
            ->when(($filters['visibility'] ?? '') === 'visible', fn($q) => $q->where('is_visible', true))
            ->when(($filters['visibility'] ?? '') === 'hidden', fn($q) => $q->where('is_visible', false))
            ->when(!empty($filters['search']), function ($query) use ($filters) {
                $search = trim($filters['search']);

                $query->where(function ($q) use ($search) {
                    if (ctype_digit($search)) {
                        $q->orWhere('id', (int) $search)
                            ->orWhere('quote_id', (int) $search);
                    }

                    $q->orWhere('comment', 'like', "%{$search}%")
                        ->orWhereHas('customer', function ($customerQuery) use ($search) {
                            $customerQuery
                                ->where('full_name', 'like', "%{$search}%")
                                ->orWhere('username', 'like', "%{$search}%");
                        })
                        ->orWhereHas('company', fn($companyQuery) => $companyQuery->where('name', 'like', "%{$search}%"));
                });
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(10)
            ->withQueryString();
    }

    public function getRatingMetrics(): array
    {
        $visible = Rating::query()->visible();

        $distribution = (clone $visible)
            ->selectRaw('stars, COUNT(*) as n')
            ->groupBy('stars')
            ->pluck('n', 'stars');

        $average = (clone $visible)->avg('stars');

        return [
            'total' => Rating::query()->count(),
            'average' => $average !== null ? round((float) $average, 1) : null,
            'this_month' => Rating::query()->where('created_at', '>=', now()->startOfMonth())->count(),
            'hidden' => Rating::query()->where('is_visible', false)->count(),
            'rated_companies' => (clone $visible)->distinct()->count('company_id'),
            // stars => count, 5 down to 1, zeros included.
            'distribution' => collect(range(Rating::MAX_STARS, Rating::MIN_STARS))
                ->mapWithKeys(fn($stars) => [$stars => (int) ($distribution[$stars] ?? 0)])
                ->all(),
        ];
    }

    public function getRatingById(int $id): ?Rating
    {
        return Rating::query()
            ->with([
                'customer:id,full_name,username,city,phone,email',
                'company:id,name,city,slug',
                'quote:id,quote_name,created_at',
                'project:id,status,progress_percent',
                'answers' => fn($q) => $q->with('question')->orderBy('question_id'),
            ])
            ->find($id);
    }

    /** Hide or show a rating. Hidden ratings leave the company average and public page. */
    public function setRatingVisibility(int $id, bool $visible): array
    {
        try {
            $rating = Rating::find($id);

            if (!$rating) {
                return ['success' => false, 'message' => 'Rating not found.'];
            }

            $rating->is_visible = $visible;
            $rating->save();

            return [
                'success' => true,
                'message' => $visible
                    ? 'Rating is visible again and counts in the company average.'
                    : 'Rating hidden. It no longer shows publicly or counts in the company average.',
            ];
        } catch (Throwable $e) {
            report($e);

            return ['success' => false, 'message' => 'Unable to update the rating. Please try again.'];
        }
    }

    /** Deleting lets the customer rate that request again. */
    public function deleteRating(int $id): array
    {
        try {
            $rating = Rating::find($id);

            if (!$rating) {
                return ['success' => false, 'message' => 'Rating not found.'];
            }

            DB::transaction(function () use ($rating) {
                foreach ($rating->answers as $answer) {
                    app(Helper::class)->archiveItem($answer, 'rating_answer', null, 'website');
                }
                app(Helper::class)->archiveItem($rating, 'rating', (int) $rating->customer_id, 'website');
                $rating->answers()->delete();
                $rating->delete();
            });

            return ['success' => true, 'message' => 'Rating deleted. The customer can rate this request again.'];
        } catch (Throwable $e) {
            report($e);

            return ['success' => false, 'message' => 'Unable to delete the rating. Please try again.'];
        }
    }

    public function getRatingCompanyOptions()
    {
        return SolarCompany::query()
            ->whereHas('ratings')
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    //Ratings End

    //Rating Questions Start

    public function getRatingQuestions()
    {
        return RatingQuestion::query()
            ->withCount('answers')
            ->withAvg('answers', 'value')
            ->ordered()
            ->get();
    }

    public function findRatingQuestion(int $id): ?RatingQuestion
    {
        return RatingQuestion::find($id);
    }

    public function createRatingQuestion(array $data): array
    {
        try {
            $question = new RatingQuestion();
            $this->assignRatingQuestionFields($question, $data);
            $question->save();

            return ['success' => true, 'message' => "Question \"{$question->title_en}\" added successfully."];
        } catch (Throwable $e) {
            report($e);

            return ['success' => false, 'message' => 'Unable to save the question. Please try again.'];
        }
    }

    public function updateRatingQuestion(int $id, array $data): array
    {
        try {
            $question = RatingQuestion::find($id);

            if (!$question) {
                return ['success' => false, 'message' => 'Question not found.'];
            }

            $this->assignRatingQuestionFields($question, $data);
            $question->save();

            return ['success' => true, 'message' => "Question \"{$question->title_en}\" updated successfully."];
        } catch (Throwable $e) {
            report($e);

            return ['success' => false, 'message' => 'Unable to update the question. Please try again.'];
        }
    }

    /** Soft delete: past answers keep showing the question title. */
    public function deleteRatingQuestion(int $id): array
    {
        try {
            $question = RatingQuestion::find($id);

            if (!$question) {
                return ['success' => false, 'message' => 'Question not found.'];
            }

            app(Helper::class)->archiveItem($question, 'rating_question', null, 'website');
            $question->delete();

            return ['success' => true, 'message' => 'Question deleted. Past answers to it are kept.'];
        } catch (Throwable $e) {
            report($e);

            return ['success' => false, 'message' => 'Unable to delete the question. Please try again.'];
        }
    }

    private function assignRatingQuestionFields(RatingQuestion $question, array $data): void
    {
        $question->title_en = $data['title_en'];
        $question->title_ar = $data['title_ar'];
        $question->question_en = $data['question_en'] ?? null;
        $question->question_ar = $data['question_ar'] ?? null;
        $question->sort_order = (int) ($data['sort_order'] ?? 0);
        $question->is_active = (bool) ($data['is_active'] ?? false);
    }

    //Rating Questions End

    //Rating Values Start

    public function getRatingValues()
    {
        return RatingValue::query()->orderBy('value')->get();
    }

    /** Labels only; the 1-4 scale itself is fixed. $values = [value => [label_en, label_ar]]. */
    public function updateRatingValues(array $values): array
    {
        try {
            DB::transaction(function () use ($values) {
                foreach ($values as $value => $labels) {
                    RatingValue::query()->updateOrCreate(
                        ['value' => (int) $value],
                        ['label_en' => $labels['label_en'], 'label_ar' => $labels['label_ar']]
                    );
                }
            });

            return ['success' => true, 'message' => 'Rating values saved successfully.'];
        } catch (Throwable $e) {
            report($e);

            return ['success' => false, 'message' => 'Unable to save the rating values. Please try again.'];
        }
    }

    //Rating Values End

    //Settings Start

    public function getSettings(): array
    {
        cache()->forget(Setting::MAINTENANCE_CACHE_KEY);
        cache()->forget(Setting::APP_OFFLINE_CACHE_KEY);
        cache()->forget(Setting::SITE_DESIGN_CACHE_KEY);

        return [
            'max_open_quotes' => Setting::maxOpenQuotes(),
            'site_design' => Setting::siteDesign(),
            'maintenance' => Setting::maintenance(),
            'app_offline' => Setting::appOffline(),
            'company_ads' => Setting::companyAdsAccess(),
            'quote_limit_customers' => $this->getQuoteLimitCustomers(),
            'notification_access_companies' => $this->getNotificationAccessCompanies(),
            'api_endpoints' => ApiEndpoint::query()->orderByDesc('is_active')->orderBy('name')->get(),
            'home_sections' => HomeSection::allForAdmin(),
            // Live app slides per placement, for the hints on the App Home card.
            'live_slides_by_placement' => AppSlider::currentlyVisible()
                ->whereIn('platform', ['app', 'both'])
                ->selectRaw('placement, COUNT(*) as total')
                ->groupBy('placement')
                ->pluck('total', 'placement'),
        ];
    }

    public function updateHomeSection(string $key, array $data): array
    {
        try {
            HomeSection::query()->updateOrCreate(['key' => $key], [
                'is_visible' => (bool) $data['is_visible'],
                'show_companies' => (bool) $data['show_companies'],
                'title_en' => filled($data['title_en'] ?? null) ? trim($data['title_en']) : null,
                'title_ar' => filled($data['title_ar'] ?? null) ? trim($data['title_ar']) : null,
            ]);
            HomeSection::clearCache();

            $label = HomeSection::SECTIONS[$key] ?? $key;

            return [
                'success' => true,
                'message' => "{$label} saved. The app shows the change on its next refresh.",
            ];
        } catch (Throwable $e) {
            report($e);

            return ['success' => false, 'message' => 'Unable to save the Home section. Please try again.'];
        }
    }

    //Send Email Start

    /** Companies offered as suggestions in the "Email to" field. */
    public function getCompanyEmailOptions()
    {
        return SolarCompany::query()
            ->whereNotNull('email')
            ->where('email', '!=', '')
            ->orderBy('name')
            ->get(['id', 'name', 'email']);
    }

    /** Sends the admin's email from info@ (bcc to the owner) and logs it. */
    public function sendCompanyEmail(array $data): array
    {
        $sent = [];
        $failed = [];

        foreach ($data['emails'] as $email) {
            try {
                $companyName = $data['company_name'] ?? SolarCompany::query()->where('email', $email)->value('name');

                Mail::to($email)->send(new CompanyJoinRequestMail(
                    $data['subject'],
                    $data['message'],
                    $data['lang'],
                    $companyName
                ));
                SentEmail::query()->create([
                    'recipient_email' => $email,
                    'recipient_name' => $companyName,
                    'subject' => $data['subject'],
                    'message' => $data['message'],
                    'lang' => $data['lang'],
                    'sent_at' => now(),
                ]);
                $sent[] = $email;
            } catch (Throwable $e) {
                report($e);
                $failed[] = $email;
            }
        }

        if ($sent) {
            ActivityLogger::log('email_sent', 'Admin emailed ' . count($sent) . ' recipient(s): ' . $data['subject'], null, [
                'to' => $sent,
                'subject' => $data['subject'],
                'lang' => $data['lang'],
            ], null, 'notifications');
        }

        if (! $sent) {
            return [
                'success' => false,
                'message' => 'The email could not be sent to any of the selected recipients.',
            ];
        }

        if ($failed) {
            return [
                'success' => false,
                'message' => 'Sent to ' . count($sent) . ' recipient(s). Failed: ' . implode(', ', $failed)
                    . '. Retry only the failed addresses.',
            ];
        }

        return [
            'success' => true,
            'message' => 'Email sent separately to ' . count($sent) . ' recipient(s).',
        ];
    }

    //Send Email End

    //API Endpoints Start

    public function createApiEndpoint(array $data): array
    {
        try {
            $endpoint = DB::transaction(function () use ($data) {
                // The first endpoint becomes the active one, so one is always active.
                $isFirst = !ApiEndpoint::query()->exists();

                return ApiEndpoint::create($this->apiEndpointFields($data) + ['is_active' => $isFirst]);
            });

            cache()->forget(ApiEndpoint::CONFIG_CACHE_KEY);

            return ['success' => true, 'message' => "API {$endpoint->name} added."];
        } catch (Throwable $e) {
            report($e);

            return ['success' => false, 'message' => 'Unable to add the API. Please try again.'];
        }
    }

    public function updateApiEndpoint(int $id, array $data): array
    {
        try {
            $endpoint = ApiEndpoint::find($id);

            if (!$endpoint) {
                return ['success' => false, 'message' => 'API not found.'];
            }

            $endpoint->update($this->apiEndpointFields($data));
            cache()->forget(ApiEndpoint::CONFIG_CACHE_KEY);

            // The app now talks to a new URL: old tokens are useless there, so customers log in again.
            $signedOut = $endpoint->is_active && $endpoint->wasChanged('base_url')
                ? $this->revokeAllCustomerSessions()
                : 0;

            return [
                'success' => true,
                'message' => "API {$endpoint->name} saved" . ($endpoint->is_online ? ' (online).' : ' (offline).')
                    . ($signedOut ? " {$signedOut} customer(s) were signed out and must log in again." : ''),
            ];
        } catch (Throwable $e) {
            report($e);

            return ['success' => false, 'message' => 'Unable to save the API. Please try again.'];
        }
    }

    /** Makes this endpoint the only active one, in one transaction (never two at once). */
    public function activateApiEndpoint(int $id): array
    {
        try {
            $endpoint = DB::transaction(function () use ($id) {
                $endpoint = ApiEndpoint::query()->lockForUpdate()->find($id);

                if (!$endpoint) {
                    return null;
                }

                ApiEndpoint::query()->whereKeyNot($id)->where('is_active', true)->update(['is_active' => false]);
                $endpoint->update(['is_active' => true]);

                return $endpoint;
            });

            if (!$endpoint) {
                return ['success' => false, 'message' => 'API not found.'];
            }

            cache()->forget(ApiEndpoint::CONFIG_CACHE_KEY);

            // Switched to another API: customers log in again against it.
            $signedOut = $endpoint->wasChanged('is_active') ? $this->revokeAllCustomerSessions() : 0;

            return [
                'success' => true,
                'message' => "The app now uses {$endpoint->name} ({$endpoint->base_url})."
                    . ($endpoint->is_online ? '' : ' It is offline, so the app shows the offline message until you turn it online.')
                    . ($signedOut ? " {$signedOut} customer(s) were signed out and must log in again." : ''),
            ];
        } catch (Throwable $e) {
            report($e);

            return ['success' => false, 'message' => 'Unable to change the active API. Please try again.'];
        }
    }

    public function deleteApiEndpoint(int $id): array
    {
        try {
            $endpoint = ApiEndpoint::find($id);

            if (!$endpoint) {
                return ['success' => false, 'message' => 'API not found.'];
            }

            if ($endpoint->is_active) {
                return ['success' => false, 'message' => 'The active API cannot be deleted. Make another API active first.'];
            }

            app(Helper::class)->archiveItem($endpoint, 'api_endpoint', null, 'website');
            $endpoint->delete();
            cache()->forget(ApiEndpoint::CONFIG_CACHE_KEY);

            return ['success' => true, 'message' => "API {$endpoint->name} deleted."];
        } catch (Throwable $e) {
            report($e);

            return ['success' => false, 'message' => 'Unable to delete the API. Please try again.'];
        }
    }

    private function apiEndpointFields(array $data): array
    {
        return [
            'name' => strtoupper(trim($data['name'])),
            'base_url' => rtrim(trim($data['base_url']), '/'),
            'is_online' => (bool) ($data['is_online'] ?? false),
            'offline_message_en' => $data['offline_message_en'] ?? null,
            'offline_message_ar' => $data['offline_message_ar'] ?? null,
        ];
    }

    //API Endpoints End

    /**
     * Customers who may get a higher open-request limit: registered (active) and with
     * at least one completed project. Customers already raised come first.
     */
    public function getQuoteLimitCustomers()
    {
        $completedProjects = Project::query()
            ->selectRaw('COUNT(*)')
            ->whereColumn('tbl_projects.customer_id', 'tbl_customers.id')
            ->where('status', 'completed');

        return Customer::query()
            ->where('status', 'active')
            ->where('is_active', true)
            ->whereExists(fn($q) => $q->from('tbl_projects')
                ->whereColumn('tbl_projects.customer_id', 'tbl_customers.id')
                ->where('status', 'completed')
                ->whereNull('tbl_projects.deleted_at'))
            ->select(['id', 'username', 'full_name', 'phone', 'max_open_quotes'])
            ->selectSub($completedProjects, 'completed_projects')
            ->orderByRaw('max_open_quotes IS NULL')
            ->orderBy('full_name')
            ->get();
    }

    public function setCustomerQuoteLimit(int $customerId, ?int $limit): array
    {
        try {
            $customer = $this->getQuoteLimitCustomers()->firstWhere('id', $customerId);

            if (!$customer) {
                return [
                    'success' => false,
                    'message' => 'Only registered customers with at least one completed project can get a higher limit.',
                ];
            }

            $default = Setting::maxOpenQuotes();
            $name = $customer->full_name ?: $customer->username;

            // Removing, or choosing the default itself, just goes back to the default.
            $customer = Customer::find($customerId);
            $customer->max_open_quotes = $limit !== null && $limit !== $default ? $limit : null;
            $customer->save();

            $own = $customer->max_open_quotes;

            return [
                'success' => true,
                'message' => $own
                    ? "{$name} can now have up to {$own} open " . Str::plural('request', $own) . '.'
                    : "{$name} is back to the default limit of {$default} open " . Str::plural('request', $default) . '.',
            ];
        } catch (Throwable $e) {
            report($e);

            return ['success' => false, 'message' => 'Unable to update the customer limit. Please try again.'];
        }
    }

    public function getNotificationAccessCompanies()
    {
        return SolarCompany::query()
            ->where('status', '!=', 'deleted')
            ->orderBy('name')
            ->get(['id', 'name', 'city', 'can_notify_all_customers', 'all_customers_monthly_limit']);
    }

    /** Lets a company notify all customers, or puts it back to only its own. */
    public function setCompanyNotificationLimit(int $companyId, ?int $limit): array
    {
        try {
            $company = $this->getNotificationAccessCompanies()->firstWhere('id', $companyId);

            if (!$company) {
                return ['success' => false, 'message' => 'Company not found.'];
            }

            $company->all_customers_monthly_limit = $limit;
            $company->save();

            return [
                'success' => true,
                'message' => $limit === null
                    ? "{$company->name} now has no monthly limit."
                    : "{$company->name} can now make {$limit} sends to all customers each month.",
            ];
        } catch (Throwable $e) {
            report($e);

            return ['success' => false, 'message' => 'Unable to update the company. Please try again.'];
        }
    }

    public function setCompanyNotificationAccess(int $companyId, bool $canNotifyAll): array
    {
        try {
            $company = $this->getNotificationAccessCompanies()->firstWhere('id', $companyId);

            if (!$company) {
                return ['success' => false, 'message' => 'Company not found.'];
            }

            $company->can_notify_all_customers = $canNotifyAll;
            $company->save();

            return [
                'success' => true,
                'message' => $canNotifyAll
                    ? "{$company->name} can now notify all customers."
                    : "{$company->name} can now notify only its own customers.",
            ];
        } catch (Throwable $e) {
            report($e);

            return ['success' => false, 'message' => 'Unable to update the company. Please try again.'];
        }
    }

    public function updateSettings(array $data): array
    {
        try {
            $wasInMaintenance = Setting::maintenance()['enabled'];
            $wasOffline = Setting::appOffline()['enabled'];

            Setting::set('max_open_quotes', (int) $data['max_open_quotes']);

            Setting::set('site_design', $data['site_design']);
            cache()->forget(Setting::SITE_DESIGN_CACHE_KEY);

            Setting::set('company_ads_audience', $data['company_ads_audience']);
            Setting::set('company_ads_company_ids', json_encode(array_values(array_map('intval', $data['company_ads_company_ids'] ?? []))));
            cache()->forget(Setting::COMPANY_ADS_CACHE_KEY);
            Setting::set('app_offline_enabled', !empty($data['app_offline_enabled']) ? '1' : '0');
            foreach (['message_en', 'message_ar'] as $field) {
                Setting::set("app_offline_{$field}", $data["app_offline_{$field}"] ?? null);
            }

            Setting::set('maintenance_enabled', !empty($data['maintenance_enabled']) ? '1' : '0');
            Setting::set('maintenance_prelaunch', !empty($data['maintenance_prelaunch']) ? '1' : '0');
            foreach (['title_en', 'title_ar', 'message_en', 'message_ar', 'until'] as $field) {
                Setting::set("maintenance_{$field}", $data["maintenance_{$field}"] ?? null);
            }

            cache()->forget(Setting::MAINTENANCE_CACHE_KEY);
            cache()->forget(Setting::APP_OFFLINE_CACHE_KEY);

            $nowInMaintenance = !empty($data['maintenance_enabled']);
            $nowOffline = !empty($data['app_offline_enabled']);

            return [
                'success' => true,
                'message' => 'Settings saved successfully.' . match (true) {
                    $nowInMaintenance && !$wasInMaintenance => ' Maintenance mode is ON: visitors now see the maintenance page.',
                    !$nowInMaintenance && $wasInMaintenance => ' Maintenance mode is OFF: the website is live again.',
                    default => '',
                } . match (true) {
                    $nowOffline && !$wasOffline => ' The app is now OFFLINE for all customers.',
                    !$nowOffline && $wasOffline => ' The app is back ONLINE for all customers.',
                    default => '',
                },
            ];
        } catch (Throwable $e) {
            report($e);

            return ['success' => false, 'message' => 'Unable to save the settings. Please try again.'];
        }
    }

    //Settings End

    //Database Backups Start

    public function getDatabaseBackups(): array
    {
        return DatabaseBackup::all();
    }

    public function createDatabaseBackup(): array
    {
        try {
            $started = microtime(true);
            $name = DatabaseBackup::create();
            $size = filesize(DatabaseBackup::path($name));

            ActivityLogger::log('created', "Admin created database backup {$name}", null, [
                'file' => $name,
                'size_bytes' => $size,
            ], null, 'system');

            return [
                'success' => true,
                'message' => "Backup {$name} created (" . $this->humanSize($size) . ', ' . round(microtime(true) - $started, 1) . 's).',
            ];
        } catch (Throwable $e) {
            report($e);

            return ['success' => false, 'message' => 'Backup failed: ' . $e->getMessage()];
        }
    }

    /** Admin → System → Server Tools: what can run here, and the paths it uses. */
    public function getServerToolsStatus(): array
    {
        return \App\Support\ServerTools::status();
    }

    /** The newest lines of storage/logs/laravel.log. */
    public function getServerLog(): array
    {
        return \App\Support\ServerTools::logTail();
    }

    public function clearServerLog(): array
    {
        if (!\App\Support\ServerTools::clearLog()) {
            return ['success' => false, 'message' => 'Could not empty laravel.log (check the file permissions).'];
        }

        ActivityLogger::log('server_log_cleared', 'Admin emptied storage/logs/laravel.log', null, [], null, 'system');

        return ['success' => true, 'message' => 'laravel.log was emptied.'];
    }

    /** Runs one deploy action on the hosting and writes it to the activity log. */
    public function runServerTool(string $action): array
    {
        $title = \App\Support\ServerTools::ACTIONS[$action]['title'] ?? $action;

        try {
            $result = \App\Support\ServerTools::run($action);
        } catch (Throwable $e) {
            return ['success' => false, 'message' => $title . ': ' . $e->getMessage(), 'output' => null];
        }

        ActivityLogger::log(
            $result['success'] ? 'server_tool_run' : 'server_tool_failed',
            "Admin ran server tool \"{$title}\"" . ($result['success'] ? '' : ' (failed)'),
            null,
            ['action' => $action, 'seconds' => $result['seconds'], 'output' => mb_substr($result['output'], -4000)],
            null,
            'system'
        );

        return [
            'success' => $result['success'],
            'message' => $result['success']
                ? "{$title} finished in {$result['seconds']}s."
                : "{$title} failed after {$result['seconds']}s. See the output below.",
            'output' => $result['output'],
        ];
    }

    public function getDatabaseBackupPath(string $name): ?string
    {
        return DatabaseBackup::path($name);
    }

    public function deleteDatabaseBackup(string $name): array
    {
        if (!DatabaseBackup::delete($name)) {
            return ['success' => false, 'message' => 'Backup not found.'];
        }

        ActivityLogger::log('deleted', "Admin deleted database backup {$name}", null, ['file' => $name], null, 'system');

        return ['success' => true, 'message' => "Backup {$name} deleted."];
    }

    private function humanSize(int $bytes): string
    {
        return match (true) {
            $bytes >= 1048576 => round($bytes / 1048576, 1) . ' MB',
            $bytes >= 1024 => round($bytes / 1024, 1) . ' KB',
            default => $bytes . ' B',
        };
    }

    //Database Backups End

    //Activity Logs Start

    public function getActivityLogs(array $filters = []): LengthAwarePaginator
    {
        return $this->activityLogsQuery($filters)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString();
    }

    /** Same filters as the list, oldest first, streamed for the CSV export. */
    public function activityLogsForExport(array $filters = [])
    {
        return $this->activityLogsQuery($filters)
            ->orderBy('created_at')
            ->orderBy('id')
            ->cursor();
    }

    public function getActivityLogById(int $id): ?ActivityLog
    {
        return ActivityLog::find($id);
    }

    public function getActivityLogMetrics(): array
    {
        $today = now()->startOfDay();
        $todayLogs = ActivityLog::query()->where('created_at', '>=', $today);

        $byActor = (clone $todayLogs)
            ->selectRaw('actor_type, COUNT(*) as n')
            ->groupBy('actor_type')
            ->pluck('n', 'actor_type');

        return [
            'today' => (clone $todayLogs)->count(),
            'logins_today' => (clone $todayLogs)->where('action', 'login')->count(),
            'failed_today' => (clone $todayLogs)->whereIn('action', ['login_failed', 'login_blocked'])->count(),
            'deletions_today' => (clone $todayLogs)->whereIn('action', ['deleted', 'force_deleted', 'account_deleted'])->count(),
            'by_actor' => collect(ActivityLog::ACTOR_TYPES)
                ->mapWithKeys(fn($label, $type) => [$type => (int) ($byActor[$type] ?? 0)])
                ->all(),
            'total' => ActivityLog::query()->count(),
        ];
    }

    private function activityLogsQuery(array $filters)
    {
        return ActivityLog::query()
            ->when(!empty($filters['actor_type']), fn($q) => $q->where('actor_type', $filters['actor_type']))
            ->when(!empty($filters['actor_id']), fn($q) => $q->where('actor_id', (int) $filters['actor_id']))
            ->when(!empty($filters['action']), fn($q) => $q->where('action', $filters['action']))
            ->when(!empty($filters['category']), fn($q) => $q->where('category', $filters['category']))
            ->when(!empty($filters['subject_type']), fn($q) => $q->where('subject_type', $filters['subject_type']))
            ->when(!empty($filters['subject_id']), fn($q) => $q->where('subject_id', (int) $filters['subject_id']))
            ->when(!empty($filters['from']), fn($q) => $q->where('created_at', '>=', Carbon::parse($filters['from'])->startOfDay()))
            ->when(!empty($filters['to']), fn($q) => $q->where('created_at', '<=', Carbon::parse($filters['to'])->endOfDay()))
            ->when(!empty($filters['search']), function ($query) use ($filters) {
                $search = trim($filters['search']);

                $query->where(function ($q) use ($search) {
                    $q->where('description', 'like', "%{$search}%")
                        ->orWhere('actor_name', 'like', "%{$search}%")
                        ->orWhere('subject_label', 'like', "%{$search}%")
                        ->orWhere('ip_address', 'like', "%{$search}%");
                });
            });
    }

    //Activity Logs End

    public function getArchivedItems(array $filters = []): LengthAwarePaginator
    {
        return ArchivedItem::query()
            ->with('customer')
            ->when(!empty($filters['type']), fn($q) => $q->where('type', $filters['type']))
            ->when(!empty($filters['source']), fn($q) => $q->where('source', $filters['source']))
            ->when(!empty($filters['customer_id']), fn($q) => $q->where('customer_id', (int) $filters['customer_id']))
            ->when(!empty($filters['from']), fn($q) => $q->where('created_at', '>=', Carbon::parse($filters['from'])->startOfDay()))
            ->when(!empty($filters['to']), fn($q) => $q->where('created_at', '<=', Carbon::parse($filters['to'])->endOfDay()))
            ->when(!empty($filters['search']), function ($query) use ($filters) {
                $search = trim($filters['search']);
                $query->where(function ($q) use ($search) {
                    $q->where('type', 'like', "%{$search}%")
                        ->orWhere('source', 'like', "%{$search}%");

                    if (ctype_digit($search)) {
                        $q->orWhere('item_id', (int) $search)
                            ->orWhere('customer_id', (int) $search);
                    }
                });
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString();
    }

    public function deleteArchivedItem(ArchivedItem $item): void
    {
        $item->delete();
    }

    //Deal withdrawals Start

    /** Companies backing out of accepted deals: requests to decide first, then history. */
    public function getProjectCancellations(array $filters = []): LengthAwarePaginator
    {
        $search = trim((string) ($filters['search'] ?? ''));

        return ProjectCancellation::query()
            ->with(['company:id,name', 'customer:id,full_name,username,phone', 'quote:id,quote_name'])
            ->when(!empty($filters['status']), fn($query) => $query->where('status', $filters['status']))
            ->when(!empty($filters['company_id']), fn($query) => $query->where('company_id', (int) $filters['company_id']))
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('note', 'like', "%{$search}%")
                        ->orWhereHas('company', fn($company) => $company->where('name', 'like', "%{$search}%"))
                        ->orWhereHas('customer', fn($customer) => $customer->where('full_name', 'like', "%{$search}%")->orWhere('username', 'like', "%{$search}%"));

                    $id = (int) ltrim(preg_replace('/\D/', '', $search), '0');
                    if ($id > 0) {
                        $q->orWhere('quote_id', $id)->orWhere('project_id', $id);
                    }
                });
            })
            // Waiting requests first, then newest.
            ->orderByRaw('status = ? DESC', [ProjectCancellation::REQUESTED])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString();
    }

    public function getProjectCancellationMetrics(): array
    {
        $recent = now()->subDays(ProjectCancellation::WINDOW_DAYS);

        return [
            'requested' => ProjectCancellation::query()->where('status', ProjectCancellation::REQUESTED)->count(),
            'done_recent' => ProjectCancellation::query()->whereIn('status', ProjectCancellation::DONE_STATUSES)->where('created_at', '>=', $recent)->count(),
            'reopened_recent' => (int) ProjectCancellation::query()->whereIn('status', ProjectCancellation::DONE_STATUSES)->where('created_at', '>=', $recent)->sum('reopened_offers'),
            // Companies at or over the limit right now.
            'flagged_companies' => ProjectCancellation::query()
                ->countedRecently()
                ->select('company_id')
                ->groupBy('company_id')
                ->havingRaw('COUNT(*) >= ?', [ProjectCancellation::FLAG_THRESHOLD])
                ->get()
                ->count(),
        ];
    }

    public function getProjectCancellation(int $id): ProjectCancellation
    {
        return ProjectCancellation::query()
            ->with(['company', 'customer', 'quote', 'offer', 'admin:id,username', 'project.updates'])
            ->findOrFail($id);
    }

    /** Withdrawal counts for the company details page. */
    public function getCompanyWithdrawalSummary(int $companyId): array
    {
        $recent = ProjectCancellation::recentCountFor($companyId);

        return [
            'recent' => $recent,
            'total' => ProjectCancellation::query()->where('company_id', $companyId)->whereIn('status', ProjectCancellation::DONE_STATUSES)->count(),
            'requested' => ProjectCancellation::query()->where('company_id', $companyId)->where('status', ProjectCancellation::REQUESTED)->count(),
            'flagged' => $recent >= ProjectCancellation::FLAG_THRESHOLD,
            'threshold' => ProjectCancellation::FLAG_THRESHOLD,
            'window_days' => ProjectCancellation::WINDOW_DAYS,
        ];
    }

    /**
     * The admin agrees to the company's request: the project is cancelled and the request
     * reopens, as for a withdrawal. $countsAgainst = false waives it (e.g. a real emergency).
     */
    public function approveProjectCancellation(int $id, bool $countsAgainst, ?string $note): ProjectCancellation
    {
        $adminId = auth('admin')->id();
        $reopenedIds = [];

        $cancellation = DB::transaction(function () use ($id, $countsAgainst, $note, $adminId, &$reopenedIds) {
            $cancellation = ProjectCancellation::query()->whereKey($id)->lockForUpdate()->firstOrFail();

            if ($cancellation->status !== ProjectCancellation::REQUESTED) {
                throw ValidationException::withMessages(['status' => 'This request was already decided.']);
            }

            $project = Project::query()->whereKey($cancellation->project_id)->lockForUpdate()->first();

            if (!$project || $project->status === Project::COMPLETED) {
                throw ValidationException::withMessages(['status' => 'The project is completed or no longer exists, so it cannot be cancelled. Reject the request instead.']);
            }

            $cancellation->fill([
                'status' => ProjectCancellation::APPROVED,
                'counts_against_company' => $countsAgainst,
                'admin_id' => $adminId,
                'admin_note' => $note,
                'decided_at' => now(),
            ]);

            $reopenedIds = OfferWithdrawal::endDeal($project, $cancellation, 'admin', $adminId ? (int) $adminId : null);

            return $cancellation;
        });

        OfferWithdrawal::notifyDealEnded($cancellation, $reopenedIds, true, CompanyOfferDecisionMail::CANCEL_APPROVED, [
            'adminNote' => $note,
        ]);

        return $cancellation;
    }

    /** The admin says no: the project carries on, and the company is told why. */
    public function rejectProjectCancellation(int $id, string $note): ProjectCancellation
    {
        $cancellation = ProjectCancellation::query()->findOrFail($id);

        if ($cancellation->status !== ProjectCancellation::REQUESTED) {
            throw ValidationException::withMessages(['status' => 'This request was already decided.']);
        }

        $cancellation->fill([
            'status' => ProjectCancellation::REJECTED,
            'admin_id' => auth('admin')->id(),
            'admin_note' => $note,
            'decided_at' => now(),
        ])->save();

        if ($cancellation->company_quotation_id) {
            \App\Jobs\SendCompanyOfferDecisionEmail::dispatch((int) $cancellation->company_quotation_id, CompanyOfferDecisionMail::CANCEL_REJECTED, [
                'adminNote' => $note,
                'reasonText' => $cancellation->reasonText('en'),
            ]);
        }

        ActivityLogger::log('cancellation_rejected', 'Cancellation request rejected on request ' . OfferWithdrawal::reference((int) $cancellation->quote_id), null, [
            'quote_id' => (int) $cancellation->quote_id,
            'cancellation_id' => (int) $cancellation->id,
        ], null, 'projects');

        return $cancellation;
    }

    /** Count a finished withdrawal against the company, or waive it. */
    public function setProjectCancellationCounts(int $id, bool $counts): ProjectCancellation
    {
        $cancellation = ProjectCancellation::query()->findOrFail($id);

        if (!$cancellation->isDone()) {
            throw ValidationException::withMessages(['status' => 'Only a finished withdrawal can be counted or waived.']);
        }

        $cancellation->counts_against_company = $counts;
        $cancellation->save();

        ActivityLogger::log($counts ? 'withdrawal_counted' : 'withdrawal_waived', ($counts ? 'Withdrawal counted' : 'Withdrawal waived')
            . ' on request ' . OfferWithdrawal::reference((int) $cancellation->quote_id), null, [
            'cancellation_id' => (int) $cancellation->id,
            'company_id' => (int) $cancellation->company_id,
        ], null, 'companies');

        return $cancellation;
    }

    //Deal withdrawals End
}
