<?php

namespace App\Repositories;

use App\Helpers\Helper;
use App\Jobs\SendCustomerWelcomeEmail;
use App\Jobs\SendNewCustomerRegistrationAdminEmail;
use App\Mail\ContactMessageMail;
use App\Mail\NewCompanyRegisteredMail;
use Illuminate\Support\Facades\Mail;
use App\Models\AppVersion;
use App\Models\CompanyCarousel;
use App\Models\Customer;
use App\Models\LegalSection;
use App\Models\SolarCompany;
use App\Models\Visitor;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class MainRepository
{
    public function __construct()
    {
        //
    }

    public function getCompanies(): Collection
    {
        return SolarCompany::query()
            ->whereIn('status', ['approved', 'pending'])
            ->where('is_active', true)
            ->where('is_verified', true)
            ->orderByDesc('created_at')
            ->get();
    }

    /** Home hero count: companies a visitor can actually get offers from (not hidden from Company Carousel). */
    public function verifiedCount(): int
    {
        return SolarCompany::where('is_verified', true)
            ->where('is_active', true)
            ->where('status', 'approved')
            ->where('on_app', true)
            ->count();
    }

    public function pendingCount(): int
    {
        return SolarCompany::where('status', 'pending')->count();
    }

    public function inactiveCount(): int
    {
        return SolarCompany::where('is_active', false)->count();
    }

    // public function getCompanyBySlug(string $slug): ?SolarCompany
    // {
    //     return SolarCompany::query()
    //         ->where('slug', $slug)
    //         ->where('status', 'approved')
    //         ->where('is_active', true)
    //         ->first();
    // }

    public function getCompanyBySlug(string $slug): ?SolarCompany
    {
        return SolarCompany::query()
            ->where('slug', $slug)
            ->where('status', 'approved')
            ->where('is_active', true)
            ->with([
                'products' => function ($query) {
                    $query->where('is_active', true)
                        ->with(['supplier', 'specs']);
                },
            ])
            ->first();
    }

    /** Average stars and count of visible ratings, e.g. ['rating' => 4.6, 'reviews' => 23]. */
    public function getCompanyRatingSummary(SolarCompany $company): array
    {
        return $company->ratingSummary();
    }

    /** Latest visible reviews for the public profile page. */
    public function getCompanyReviews(int $companyId): array
    {
        return app(Helper::class)->companyReviews($companyId);
    }

    /** Queues the "new company sign-up" email to the admin. Never fails the sign-up. */
    private function notifyAdminOfNewCompany(SolarCompany $company): void
    {
        try {
            Mail::to(config('mail.admin_notify_address'))->queue(new NewCompanyRegisteredMail([
                'id' => (int) $company->id,
                'name' => (string) $company->name,
                'username' => (string) $company->username,
                'email' => $company->email,
                'phone' => $company->phone,
                'city' => $company->city,
                'registered_at' => now()->format('M d, Y H:i'),
            ]));
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function registerCompany(array $data): array
    {
        try {
            $company = DB::transaction(function () use ($data) {
                $baseSlug = Str::slug($data['name']) ?: 'solar-company';
                $slug = $baseSlug;
                $counter = 1;

                while (SolarCompany::where('slug', $slug)->exists()) {
                    $slug = $baseSlug . '-' . $counter++;
                }

                $company = new SolarCompany();

                $company->name = $data['name'];
                $company->slug = $slug;
                $company->username = $data['username'];
                $company->email = $data['email'];
                $company->phone = $data['phone'];
                $company->city = $data['city'];
                $company->services = $data['services'];
                $company->ar_services = $data['ar_services'];
                $company->description = $data['description'];
                $company->ar_description = $data['ar_description'];
                $company->password = Hash::make($data['password']);
                $company->social_media = $data['social_media'] ?? null;
                $company->year_of_exp = $data['year_of_exp'] ?? null;
                $company->number_of_projects = $data['number_of_projects'] ?? null;

                // The administrator will enter the license number later.
                $company->license_number = null;

                // Logo path generated by the registration controller.
                $company->logo_path = $data['logo_path'] ?? null;

                // Awaiting administrator approval.
                $company->status = 'pending';
                $company->is_verified = false;
                $company->is_active = false;

                $company->save();

                return $company;
            });

            $this->notifyAdminOfNewCompany($company);

            return [
                'success' => true,
                'message' => app()->getLocale() === 'ar'
                    ? 'تم تسجيل حساب شركتك بنجاح. يرجى الانتظار حتى تتم الموافقة على الحساب.'
                    : 'Your company account has been registered successfully. Please wait for approval.',
                'company' => $company,
            ];
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'message' => 'Registration could not be completed. Please try again.',
            ];
        }
    }

    public function storeCustomer(array $data)
    {
        try {
            $customer = new Customer();

            $customer->username = $data['username'];
            $customer->full_name = $data['full_name'];
            $customer->phone = $data['phone'];
            $customer->email = $data['email'];
            $customer->gender = $data['gender'];
            $customer->city = $data['city'];
            $customer->address = $data['address'];
            $customer->password = $data['password'];
            // From the home page calculator, already checked by CalculatorLoad (or null).
            $customer->pending_load = $data['pending_load'] ?? null;

            // Active straight away: the customer can log in to the app without admin approval.
            $customer->status = 'active';
            $customer->is_active = true;
            $customer->registration_source = 'website';
            $customer->preferred_language = app()->getLocale() === 'ar' ? 'ar' : 'en';

            if ($customer->save()) {
                try {
                    SendNewCustomerRegistrationAdminEmail::dispatch((int) $customer->id, 'website')->afterCommit();
                } catch (Throwable $e) {
                    // Admin notification failure must not invalidate a completed sign-up.
                    report($e);
                }

                Log::info('Customer registered; dispatching welcome email.', [
                    'customer_id' => $customer->id,
                    'locale' => app()->getLocale(),
                ]);

                SendCustomerWelcomeEmail::dispatch(
                    (int) $customer->id,
                    app()->getLocale()
                )->afterCommit();

                return [
                    'success' => true,
                    'message' => app()->getLocale() === 'ar'
                        ? 'تم تسجيل حسابك بنجاح، وهو جاهز للاستخدام الآن.'
                        : 'Your account has been registered successfully and is ready to use.',
                    'customer' => $customer,
                ];
            }

            return [
                'success' => false,
                'message' => app()->getLocale() === 'ar'
                    ? 'تعذّر إكمال التسجيل. يرجى المحاولة مرة أخرى.'
                    : 'Registration could not be completed. Please try again.',
            ];
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'message' => app()->getLocale() === 'ar'
                    ? 'تعذّر إكمال التسجيل. يرجى المحاولة مرة أخرى.'
                    : 'Registration could not be completed. Please try again.',
            ];
        }
    }

    /** Store links of the customer app, keyed by platform (android / ios). Empty when none is set. */
    /**
     * Emails a website "Contact us" message to info@sunxfinder.com (queued, so the
     * visitor doesn't wait on SMTP). Reply-To is the visitor's email.
     */
    public function sendContactMessage(array $data): array
    {
        $senderTypes = [
            'customer' => 'Customer / homeowner',
            'company' => 'Solar company',
            'other' => 'Other',
        ];

        try {
            Mail::to(config('mail.contact_address'))->queue(new ContactMessageMail([
                'name' => $data['name'],
                'email' => $data['email'],
                'phone' => $data['phone'] ?? null,
                'sender_type_label' => $senderTypes[$data['sender_type']] ?? 'Other',
                'subject' => $data['subject'],
                'message' => $data['message'],
                'lang' => app()->getLocale(),
                'ip' => request()->ip(),
                'sent_at' => now()->format('d M Y, H:i'),
            ]));

            return ['success' => true];
        } catch (Throwable $e) {
            report($e);

            return ['success' => false];
        }
    }

    public function getAppDownloadLinks(): array
    {
        return AppVersion::query()
            ->whereNotNull('app_url')
            ->where('app_url', '!=', '')
            ->pluck('app_url', 'platform')
            ->all();
    }

    /** Home banner: slides set to show on the website. Cached for a minute like the app list. */
    public function getWebsiteBanners(): array
    {
        try {
            return \Illuminate\Support\Facades\Cache::remember(\App\Models\AppSlider::WEBSITE_CACHE_KEY, 60, fn() => \App\Models\AppSlider::currentlyVisible()
                ->whereIn('platform', ['website', 'both'])
                ->orderBy('sort_order')
                ->orderBy('id')
                ->limit(10)
                ->get(['id', 'name', 'description_ar', 'description_en', 'image_path', 'image_width', 'image_height', 'link_url', 'is_sponsored', 'interval_seconds'])
                ->toArray());
        } catch (\Throwable $e) {
            report($e);

            return [];
        }
    }

    /**
     * Active appliance groups with their active appliances, for the home page load
     * calculator. Same catalogue as the app's /calculator-items. Cached for 5 minutes.
     *
     * @return array<int, array{id: int, name: string, ar_name: string, items: array<int, array{id: int, name: string, ar_name: string, watts: int}>}>
     */
    public function getCalculatorCatalogue(): array
    {
        try {
            return Cache::remember('home:calculator-catalogue', 300, fn() => \App\Models\ApplianceGroup::query()
                ->where('is_active', true)
                ->with(['appliances' => fn($query) => $query
                    ->where('is_active', true)
                    ->where('watts', '>', 0)
                    ->orderBy('sort_order')
                    ->orderBy('id')])
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get()
                ->map(fn($group) => [
                    'id' => (int) $group->id,
                    'name' => (string) $group->name,
                    'ar_name' => (string) ($group->ar_name ?: $group->name),
                    'items' => $group->appliances->map(fn($item) => [
                        'id' => (int) $item->id,
                        'name' => (string) $item->name,
                        'ar_name' => (string) ($item->ar_name ?: $item->name),
                        'watts' => (int) $item->watts,
                    ])->values()->all(),
                ])
                ->filter(fn($group) => $group['items'] !== [])
                ->values()
                ->all());
        } catch (\Throwable $e) {
            report($e);

            return [];
        }
    }

    /** Where a tracked ad leads. Sliders only go to their stored web link. */
    public function getAdTarget(string $type, int $id): ?string
    {
        if ($type === 'slider') {
            $link = \App\Models\AppSlider::query()->whereKey($id)->value('link_url');

            return $link && preg_match('#^https?://#i', $link) ? $link : null;
        }

        $slug = CompanyCarousel::query()->whereKey($id)->first()?->company?->slug;

        return $slug ? route('company-profile.show', ['slug' => $slug]) : null;
    }

    public function getWebsiteCompanyCarousel(): Collection
    {
        $now = now();

        return CompanyCarousel::query()
            ->where('is_active', true)
            ->whereIn('platform', ['website', 'both'])
            ->where(function ($query) use ($now) {
                $query->whereNull('starts_at')
                    ->orWhere('starts_at', '<=', $now);
            })
            ->where(function ($query) use ($now) {
                $query->whereNull('ends_at')
                    ->orWhere('ends_at', '>=', $now);
            })
            ->whereHas('company', function ($query) {
                $query->where('status', 'approved')
                    ->where('is_verified', true)
                    ->where('is_active', true)
                    ->where('on_app', true);
            })
            // Average stars and count of visible ratings, shown on each card.
            ->with(['company' => fn($query) => $query
                ->withAvg(['ratings as visible_rating' => fn($q) => $q->where('is_visible', true)], 'stars')
                ->withCount(['ratings as visible_reviews' => fn($q) => $q->where('is_visible', true)])])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    public function recordVisitor(string $sessionId): void
    {
        // Use country codes supplied by the hosting proxy/CDN. Check each header
        // separately: a blank or placeholder Cloudflare value must not mask a
        // usable country code provided by another trusted proxy header.
        $country = null;
        foreach ([
            'CF-IPCountry',
            'CloudFront-Viewer-Country',
            'X-Vercel-IP-Country',
            'X-AppEngine-Country',
            'X-Country-Code',
            'X-Geo-Country',
            'X-GeoIP-Country-Code',
        ] as $header) {
            $candidate = strtoupper(trim((string) request()->header($header, '')));
            // Some proxy stacks append values; only the first value is authoritative.
            $candidate = trim(explode(',', $candidate, 2)[0]);

            if (preg_match('/^[A-Z]{2}$/', $candidate) && !in_array($candidate, ['XX', 'T1'], true)) {
                $country = $candidate;
                break;
            }
        }

        $visitor = Visitor::firstOrCreate(
            ['session_id' => $sessionId],
            ['country' => $country]
        );

        // Existing sessions may have been recorded before country lookup was enabled.
        if (!$visitor->country && $country) {
            $visitor->country = $country;
            $visitor->save();
        }

        // No CDN header (the usual case on shared hosting): look the IP up instead.
        // Runs after the response is sent so the home page never waits on it.
        if (!$visitor->country) {
            $ip = $this->visitorIp();
            if ($ip) {
                app()->terminating(function () use ($visitor, $ip) {
                    $country = $this->countryFromIp($ip);
                    if ($country) {
                        $visitor->forceFill(['country' => $country])->save();
                    }
                });
            }
        }
    }

    /**
     * Public IP of the visitor, or null for local/private addresses.
     */
    private function visitorIp(): ?string
    {
        $public = fn($ip) => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) ?: null;

        $ip = request()->ip();
        if ($public($ip)) {
            return $ip;
        }

        // A private REMOTE_ADDR means a local reverse proxy (nginx/LiteSpeed) sits in
        // front of PHP; the real client is the first address it forwarded.
        $forwarded = trim(explode(',', (string) request()->header('X-Forwarded-For', ''), 2)[0]);
        if ($forwarded === '') {
            $forwarded = trim((string) request()->header('X-Real-IP', ''));
        }

        return $public($forwarded);
    }

    /**
     * ISO country code for an IP, cached so each IP is looked up at most once a month.
     * Failures are cached briefly so a provider outage doesn't add a request per visit.
     */
    private function countryFromIp(string $ip): ?string
    {
        $cacheKey = 'visitor-country:' . $ip;
        $cached = Cache::get($cacheKey);
        if ($cached !== null) {
            return $cached ?: null;
        }

        $providers = [
            'https://api.country.is/' . $ip => 'country',
            'https://ipwho.is/' . $ip . '?fields=country_code' => 'country_code',
        ];

        foreach ($providers as $url => $field) {
            try {
                $response = Http::timeout(3)->connectTimeout(2)->acceptJson()->get($url);
                $code = strtoupper(trim((string) $response->json($field)));

                if ($response->successful() && preg_match('/^[A-Z]{2}$/', $code)) {
                    Cache::put($cacheKey, $code, now()->addDays(30));
                    return $code;
                }
            } catch (Throwable $e) {
                // Try the next provider.
            }
        }

        Cache::put($cacheKey, '', now()->addHour());
        Log::info('Visitor country lookup failed', ['ip' => $ip]);

        return null;
    }

    public function getVisitorCount(): int
    {
        return Visitor::count();
    }

    /**
     * The admin's text for a legal page, or null to show the built-in page
     * (nothing saved, or the table does not exist yet during a deploy).
     */
    public function getLegalPage(string $page): ?array
    {
        try {
            $rows = LegalSection::query()->forPage($page)->where('is_active', true)->get();
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        $header = $rows->firstWhere('type', 'header');
        $sections = $rows->where('type', 'section')->values();

        if (!$header || $sections->isEmpty()) {
            return null;
        }

        return [
            'header' => $header,
            'sections' => $sections,
            'contacts' => $rows->where('type', 'contact')->values(),
        ];
    }

}
