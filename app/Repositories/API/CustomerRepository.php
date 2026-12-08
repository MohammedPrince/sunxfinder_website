<?php

namespace App\Repositories\API;

use App\Helpers\Helper;
use Illuminate\Support\Str;
use App\Models\ApiEndpoint;
use App\Jobs\SendCompanyOfferDecisionEmail;
use App\Jobs\SendCustomerWelcomeEmail;
use App\Jobs\SendNewCustomerRegistrationAdminEmail;
use App\Mail\CompanyOfferDecisionMail;
use App\Models\ApplianceGroup;
use App\Models\AppVersion;
use App\Models\AppSlider;
use App\Models\CompanyCarousel;
use App\Support\AdTracker;
use App\Models\CompanyQuotation;
use App\Models\Customer;
use App\Models\CustomerTermsAcceptance;
use App\Models\CustomerComplaint;
use App\Models\CustomerDeviceToken;
use App\Models\HomeSection;
use App\Repositories\MainRepository;
use App\Repositories\OtpRepository;
use App\Models\CustomerNotification;
use App\Models\ArchivedItem;
use App\Models\Invoice;
use App\Models\LegalSection;
use App\Models\OfferPriceChange;
use App\Models\ProjectCancellation;
use App\Support\OfferWithdrawal;
use App\Models\PackageOffer;
use App\Models\PackageOfferResponse;
use App\Models\Product;
use App\Models\Project;
use App\Models\ProjectMilestone;
use App\Models\ProjectUpdate;
use App\Models\Quote;
use App\Models\Rating;
use App\Models\RatingQuestion;
use App\Models\RatingValue;
use App\Models\Setting;
use App\Models\SolarCompany;
use App\Support\ActivityLogger;
use App\Support\LegalDefaults;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use App\Support\ProjectHandover;
use Throwable;


class CustomerRepository
{
    protected Helper $helper;

    protected OtpRepository $otpRepository;

    public function __construct(Helper $helper, OtpRepository $otpRepository)
    {
        $this->helper = $helper;
        $this->otpRepository = $otpRepository;
    }

    public function login(array $data): array
    {

        $username = trim($data['username'] ?? '');
        $password = $data['password'] ?? '';

        if ($username === '' || $password === '') {
            return [
                'success' => false,
                'code' => 422,
                'message' => 'Username and password are required.',
            ];
        }

        $rateLimitKey = 'customer-login:'
            . strtolower($username)
            . '|'
            . request()->ip();

        if (RateLimiter::tooManyAttempts($rateLimitKey, 3)) {
            $seconds = RateLimiter::availableIn($rateLimitKey);

            ActivityLogger::log('login_blocked', "App sign-in locked for \"{$username}\" after too many attempts", null, [
                'username' => $username,
                'retry_after_seconds' => $seconds,
            ], ActivityLogger::guest($username), 'auth');

            return [
                'success' => false,
                'code' => 429,
                'message' => 'Too many login attempts. Please try again in'
                    . ceil($seconds / 60)
                    . ' minute(s).',
                'retry_after' => $seconds,
            ];
        }

        $customer = Customer::where('username', $username)->first();

        if (!$customer) {
            RateLimiter::hit($rateLimitKey, 300);

            ActivityLogger::log('login_failed', "Failed app sign-in: unknown username \"{$username}\"", null, [
                'username' => $username,
                'reason' => 'unknown_username',
            ], ActivityLogger::guest($username), 'auth');

            return [
                'success' => false,
                'code' => 401,
                'message' => 'Invalid username or password.',
                'attempts_remaining' => max(
                    0,
                    3 - RateLimiter::attempts($rateLimitKey)
                ),
            ];
        }

        if (!$customer->is_active) {
            ActivityLogger::log('login_blocked', "App sign-in blocked: account is {$customer->status}", $customer, [
                'status' => $customer->status,
            ], ActivityLogger::actorFor($customer), 'auth');

            return [
                'success' => false,
                'code' => 403,
                'message' => 'Account inactive, waiting for approval.',
            ];
        }

        if (!Hash::check($password, $customer->password)) {
            RateLimiter::hit($rateLimitKey, 300);

            ActivityLogger::log('login_failed', 'Failed app sign-in: wrong password', $customer, [
                'reason' => 'wrong_password',
            ], ActivityLogger::actorFor($customer), 'auth');

            return [
                'success' => false,
                'code' => 401,
                'message' => 'Invalid username or password.',
                'attempts_remaining' => max(
                    0,
                    3 - RateLimiter::attempts($rateLimitKey)
                ),
            ];
        }

        RateLimiter::clear($rateLimitKey);

        // Revoke previous tokens if only one active device is permitted.
        $customer->tokens()->delete();

        $expiresAt = Carbon::now()->addYear();

        // Shown in the admin customers list. Not in $fillable on purpose.
        $customer->forceFill(['last_login_at' => now()])->saveQuietly();

        $token = $customer->createToken(
            'sunxfinder-customer-mobile-app',
            ['*'],
            $expiresAt
        );

        ActivityLogger::log('login', 'Signed in to the mobile app', $customer, [], ActivityLogger::actorFor($customer), 'auth');

        // The Terms the customer accepted on the sign-in screen (older apps send none).
        if (!empty($data['terms'])) {
            $this->recordTermsAcceptance($customer, $data['terms'], 'login');
        }

        $customerDetails = [
            'id' => $customer->id,
            'username' => $customer->username,
            'full_name' => $customer->full_name ?? $customer->name ?? null,
            'email' => $customer->email ?? null,
            'phone' => $customer->phone ?? null,
            'gender' => $customer->gender ?? null,
            'city' => $customer->city ?? null,
            'address' => $customer->address ?? null,
            'access_token' => $token->plainTextToken,
            'token_type' => 'Bearer',
            'expires_at' => $expiresAt->toISOString(),
            'terms_accepted_version' => $customer->terms_accepted_version,
        ];

        return [
            'success' => true,
            'code' => 200,
            'message' => 'Login successful.',
            'customerDetails' => $customerDetails,
        ];
    }


    public function mainData(): array
    {
        try {
            // Authentication stays in the Repository.
            $customer = $this->helper->isCustomerAuthenticated();

            if (!$customer) {
                return [
                    'success' => false,
                    'code' => 401,
                    'message' => 'Unauthenticated.',
                ];
            }

            $customerId = (int) $customer->id;

            // Cities and profile.
            $citiesResult = $this->getCities();

            if (!($citiesResult['success'] ?? false)) {
                return [
                    'success' => false,
                    'code' => $citiesResult['code'] ?? 500,
                    'message' => $citiesResult['message'] ?? 'Unable to retrieve cities.',
                ];
            }

            $cities = $citiesResult['cities'] ?? [];


            $profileResult = $this->getProfile();

            if (!($profileResult['success'] ?? false)) {
                return [
                    'success' => false,
                    'code' => $profileResult['code'] ?? 500,
                    'message' => $profileResult['message'] ?? 'Unable to retrieve profile.',
                ];
            }

            $profile = $profileResult['profile'] ?? null;

            // Admin-editable app settings the app reads on start. max_open_quotes is this
            // customer's limit: the Settings default, or more if the admin raised it for them.
            $settings = [
                'max_open_quotes' => Setting::maxOpenQuotesFor((int) $customer->id),
            ];

            // Services: getServices() returns both languages under data.
            $servicesResult = $this->getServices();

            if (!($servicesResult['success'] ?? false)) {
                return [
                    'success' => false,
                    'code' => $servicesResult['code'] ?? 500,
                    'message' => $servicesResult['message']
                        ?? 'Unable to retrieve services.',
                ];
            }

            $services = $servicesResult['data']['services'] ?? [];
            $servicesAr = $servicesResult['data']['services_ar'] ?? [];

            // Carousels.
            $carouselsResult = $this->getCarousels();

            if (!($carouselsResult['success'] ?? false)) {
                return [
                    'success' => false,
                    'code' => $carouselsResult['code'] ?? 500,
                    'message' => $carouselsResult['message']
                        ?? 'Unable to retrieve carousels.',
                ];
            }

            $carousels = $carouselsResult['carousels'] ?? [];

            // Home slider: a failure here never blocks the rest of the home screen.
            $sliders = $this->getAppSliders()['sliders'] ?? [];

            // Same for the Home section switches: the app falls back to today's Home without them.
            $homeSections = $this->getHomeSections()['home_sections'] ?? [];

            // Companies: method requires filters and returns a paginated result.
            $companiesResult = $this->getCompanies([
                'per_page' => 50,
                'page' => 1,
                'sort' => 'newest',
            ]);

            if (!($companiesResult['success'] ?? false)) {
                return [
                    'success' => false,
                    'code' => $companiesResult['code'] ?? 500,
                    'message' => $companiesResult['message']
                        ?? 'Unable to retrieve companies.',
                ];
            }

            $companies = $companiesResult['companies'] ?? [];

            // Calculator data.
            $calculator = $this->appliancesCalculator();

            // Existing quotes: pass filters and preserve the existing quote format.
            $quotesResult = $this->getMyQuotes([]);

            if (!($quotesResult['success'] ?? false)) {
                return [
                    'success' => false,
                    'code' => $quotesResult['code'] ?? 500,
                    'message' => $quotesResult['message']
                        ?? 'Unable to retrieve quote requests.',
                ];
            }

            $myQuotes = $quotesResult['quotes'] ?? [];

            // Notifications toggle follows the customer's most recently used device token.
            $customer = $this->helper->isCustomerAuthenticated();

            $notificationsEnabled = (bool) CustomerDeviceToken::query()
                ->where('customer_id', $customer->id)
                ->orderByDesc('last_used_at')
                ->value('is_active');

            $inbox = $this->getCustomerNotifications();

            $notifications = [
                'enabled' => $notificationsEnabled,
                'unread_count' => $inbox['unread_count'] ?? 0,
                'items' => $inbox['notifications'] ?? [],
            ];

            return [
                'success' => true,
                'code' => 200,
                'message' => 'Main data loaded.',
                'profile' => $profile,
                'cities' => $cities,
                'services' => $services,
                'services_ar' => $servicesAr,
                'carousels' => $carousels,
                'home_sections' => $homeSections,
                'sliders' => $sliders,
                'companies' => $companies,
                'calculator' => $calculator,
                'my_quotes' => [
                    'quotes' => $myQuotes,
                ],
                'notifications' => $notifications,
                'app_version' => $this->getAppVersions($customerId),
                'app_status' => $this->getCustomerAppStatus($customerId),
                'app_availability' => $this->getAppAvailability($customerId),
                'settings' => $settings,
                'rating_form' => $this->getRatingForm()['data'],
                'meta' => [
                    'companies_total' => $companiesResult['meta']['total']
                        ?? count($companies),
                    'generated_at' => now()->utc()->toISOString(),
                ],
            ];
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'code' => 500,
                'message' => 'Unable to retrieve main data.',
            ];
        }
    }

    /**
     * Whether admin stopped the app for this customer, with the message in the app's
     * language (from the most recently used device), plus both languages.
     */
    private function getCustomerAppStatus(int $customerId): array
    {
        $customer = Customer::query()
            ->whereKey($customerId)
            ->first(['id', 'app_status', 'app_status_message_en', 'app_status_message_ar', 'app_status_changed_at']);

        $lang = strtolower((string) CustomerDeviceToken::query()
            ->where('customer_id', $customerId)
            ->orderByDesc('last_used_at')
            ->value('lang')) === 'ar' ? 'ar' : 'en';

        $status = $customer?->app_status === 'stopped' ? 'stopped' : 'active';
        $messageEn = $status === 'stopped' ? $customer->app_status_message_en : null;
        $messageAr = $status === 'stopped' ? $customer->app_status_message_ar : null;

        return [
            'status' => $status,
            'is_stopped' => $status === 'stopped',
            'message' => $lang === 'ar' ? ($messageAr ?: $messageEn) : ($messageEn ?: $messageAr),
            'message_en' => $messageEn,
            'message_ar' => $messageAr,
            'lang' => $lang,
            'changed_at' => $customer?->app_status_changed_at?->toISOString(),
        ];
    }

    /**
     * Whether admin took the app offline for all customers (Settings), with the message
     * in the app's language plus both languages. Messages are null while online.
     */
    private function getAppAvailability(int $customerId): array
    {
        $offline = Setting::appOffline();
        $lang = $this->customerPreferredLanguage($customerId);
        $messageEn = $offline['enabled'] ? $offline['message_en'] : null;
        $messageAr = $offline['enabled'] ? $offline['message_ar'] : null;

        return [
            'status' => $offline['enabled'] ? 'offline' : 'online',
            'is_online' => !$offline['enabled'],
            'message' => $lang === 'ar' ? ($messageAr ?: $messageEn) : ($messageEn ?: $messageAr),
            'message_en' => $messageEn,
            'message_ar' => $messageAr,
            'lang' => $lang,
            'changed_at' => $offline['changed_at'],
        ];
    }

    /**
     * Minimum supported app version per platform, managed from the admin panel.
     * A platform without a configured version is returned as null.
     * "desc" follows the language of the customer's most recently used device.
     */
    private function getAppVersions(int $customerId): array
    {
        $deviceLang = CustomerDeviceToken::query()
            ->where('customer_id', $customerId)
            ->orderByDesc('last_used_at')
            ->value('lang');

        $lang = strtolower($deviceLang ?? 'en') === 'ar' ? 'ar' : 'en';

        $defaultDesc = [
            'en' => [
                'force' => 'A new version of SunXFinder is required. Please update the app to continue.',
                'optional' => 'A new version of SunXFinder is available. Update now for the latest features and fixes.',
            ],
            'ar' => [
                'force' => 'يلزم تحديث تطبيق SunXFinder إلى الإصدار الجديد للمتابعة.',
                'optional' => 'يتوفر إصدار جديد من تطبيق SunXFinder. حدّث الآن للحصول على أحدث الميزات والإصلاحات.',
            ],
        ];

        $versions = AppVersion::query()
            ->get([
                'platform',
                'minimum_version',
                'app_url',
                'force_update',
                'description_en',
                'description_ar',
                'updated_at',
            ])
            ->keyBy('platform');

        $result = [];

        foreach (array_keys(AppVersion::PLATFORMS) as $platform) {
            $version = $versions->get($platform);

            $result[$platform] = $version ? [
                'minimum_version' => $version->minimum_version,
                'app_url' => $version->app_url,
                'force_update' => $version->force_update,
                'lang' => $lang,
                // Admin message in the device language, or the default when left empty.
                'desc' => $version->{"description_{$lang}"}
                    ?: $defaultDesc[$lang][$version->force_update ? 'force' : 'optional'],
                'updated_at' => $version->updated_at?->toISOString(),
            ] : null;
        }

        return $result;
    }

    /**
     * The API server the app must call, plus whether it is online. Read on every app
     * start, so cached for a minute; cleared whenever an admin changes an endpoint.
     */
    public function getApiConfig(): array
    {
        return cache()->remember(ApiEndpoint::CONFIG_CACHE_KEY, 60, function () {
            $format = fn(ApiEndpoint $endpoint) => [
                'name' => $endpoint->name,
                'base_url' => $endpoint->base_url,
                'is_active' => $endpoint->is_active,
                'is_online' => $endpoint->is_online,
                'status' => $endpoint->is_online ? 'online' : 'offline',
            ];

            $endpoints = ApiEndpoint::query()->orderByDesc('is_active')->orderBy('name')->get();
            $active = $endpoints->firstWhere('is_active', true);

            $defaultMessage = [
                'en' => 'SunXFinder is temporarily unavailable for maintenance. Please try again later.',
                'ar' => 'تطبيق SunXFinder غير متاح مؤقتاً للصيانة. يرجى المحاولة لاحقاً.',
            ];

            return [
                'active' => $active ? $format($active) + [
                    // Shown by the app when the active API is offline.
                    'offline_message' => $active->is_online ? null : [
                        'en' => $active->offline_message_en ?: $defaultMessage['en'],
                        'ar' => $active->offline_message_ar ?: $defaultMessage['ar'],
                    ],
                ] : null,
                'endpoints' => $endpoints->map($format)->values()->all(),
                'updated_at' => optional($endpoints->max('updated_at'))->toISOString(),
            ];
        });
    }

    public function createAccount($data): array
    {
        // Only an active account (is_active = 1) reserves the username, phone or email.
        $matchesIdentifiers = function ($query) use ($data) {
            $query->where('username', $data['username'])
                ->orWhere('phone', $data['phone']);

            if (!empty($data['email'])) {
                $query->orWhere('email', $data['email']);
            }
        };

        $existingCustomer = Customer::query()
            ->where('is_active', 1)
            ->where($matchesIdentifiers);

        if ($existingCustomer->exists()) {
            return [
                'success' => false,
                'code' => 409,
                'message' => 'Account already exists.',
            ];
        }

        $firstName = $data['first_name'] ?? null;
        $secondName = $data['second_name'] ?? null;
        $thirdName = $data['third_name'] ?? null;

        $fullName = trim(implode(' ', array_filter([
            $firstName,
            $secondName,
            $thirdName,
        ], fn($name) => $name !== null && $name !== '')));

        try {
            $customer = DB::transaction(function () use ($data, $matchesIdentifiers, $firstName, $secondName, $thirdName, $fullName) {
                // Inactive accounts (pending, suspended or deleted) still hold these values,
                // and the unique indexes would reject the new row. Release them first.
                $this->releaseInactiveCustomerIdentifiers($data, $matchesIdentifiers);

                return Customer::create([
                    'username' => $data['username'],
                    'first_name' => $firstName,
                    'second_name' => $secondName,
                    'third_name' => $thirdName,
                    'full_name' => $fullName !== '' ? $fullName : null,
                    'phone' => $data['phone'],
                    'email' => $data['email'] ?? null,
                    'registration_source' => 'app',
                    'preferred_language' => strtolower((string) ($data['lang'] ?? 'en')) === 'ar' ? 'ar' : 'en',
                    'gender' => $data['gender'] ?? null,
                    'city' => $data['city'] ?? null,
                    'address' => $data['address'] ?? null,
                    'password' => Hash::make($data['password']),
                    // Active straight away (no admin approval), like the website sign-up.
                    // The app signs the customer in right after this call.
                    'status' => 'active',
                    'is_active' => true,
                ]);
            });
        } catch (UniqueConstraintViolationException $e) {
            return [
                'success' => false,
                'code' => 409,
                'message' => 'Account already exists.',
            ];
        }

        if (!$customer) {
            return [
                'success' => false,
                'code' => 500,
                'message' => 'Account not created.',
            ];
        }

        try {
            SendNewCustomerRegistrationAdminEmail::dispatch((int) $customer->id, 'app')->afterCommit();
        } catch (Throwable $e) {
            // Admin notification failure must never invalidate a completed sign-up.
            report($e);
        }

        // Save the phone's FCM token with the new customer_id, so pushes
        // (e.g. "account approved") reach the customer before their first login.
        $deviceTokenSaved = false;

        if (!empty($data['fcm_token'])) {
            try {
                $this->saveCustomerDeviceToken(
                    (int) $customer->id,
                    $data['fcm_token'],
                    $data['platform'] ?? 'android',
                    $data['lang'] ?? 'en',
                    $data['device_name'] ?? null
                );

                $deviceTokenSaved = true;
            } catch (Throwable $e) {
                // The account exists; a token problem must not fail sign-up.
                report($e);
            }
        }

        // Same welcome email as the website sign-up (emails/customer/welcome-{en,ar}).
        if (!empty($customer->email)) {
            try {
                SendCustomerWelcomeEmail::dispatch(
                    (int) $customer->id,
                    $data['lang'] ?? app()->getLocale()
                );
            } catch (Throwable $e) {
                // A queue problem must not fail sign-up either.
                report($e);
            }
        }

        // Signed in at once: the same token login() gives, so the app opens Home
        // without asking for the password again.
        $expiresAt = Carbon::now()->addYear();
        $token = $customer->createToken('sunxfinder-customer-mobile-app', ['*'], $expiresAt);
        $customer->forceFill(['last_login_at' => now()])->saveQuietly();
        ActivityLogger::log('login', 'Signed in to the mobile app after sign-up', $customer, [], ActivityLogger::actorFor($customer), 'auth');

        $customerAccount = [
            'id' => $customer->id,
            'access_token' => $token->plainTextToken,
            'token_type' => 'Bearer',
            'expires_at' => $expiresAt->toISOString(),
            'terms_accepted_version' => $customer->terms_accepted_version,
            'username' => $customer->username,
            'full_name' => $customer->full_name,
            'first_name' => $customer->first_name,
            'second_name' => $customer->second_name,
            'third_name' => $customer->third_name,
            'phone' => $customer->phone,
            'email' => $customer->email,
            'gender' => $customer->gender,
            'city' => $customer->city,
            'address' => $customer->address,
            'device_token_saved' => $deviceTokenSaved,
        ];

        return [
            'success' => true,
            'code' => 201,
            'message' => 'Account created successfully.',
            'account' => $customerAccount,
        ];
    }

    /**
     * Frees the username/phone/email held by inactive accounts (is_active = 0) so a new
     * sign-up can use them. The old row keeps its history: each taken value gets an
     * "__old{id}" suffix, and the account is marked deleted and signed out.
     */
    private function releaseInactiveCustomerIdentifiers(array $data, \Closure $matchesIdentifiers): void
    {
        $inactive = Customer::withTrashed()
            ->where('is_active', 0)
            ->where($matchesIdentifiers)
            ->lockForUpdate()
            ->get();

        foreach ($inactive as $old) {
            $suffix = '__old' . $old->id;

            foreach (['username', 'phone', 'email'] as $field) {
                $value = $data[$field] ?? null;

                if ($value !== null && $value !== '' && strcasecmp((string) $old->{$field}, (string) $value) === 0) {
                    $old->{$field} = $old->{$field} . $suffix;
                }
            }

            $old->status = 'deleted';
            $old->is_active = false;
            $old->save();

            if (!$old->trashed()) {
                $old->delete();
            }

            // The replaced account must not stay signed in or receive pushes.
            $old->tokens()->delete();
            CustomerDeviceToken::query()->where('customer_id', $old->id)->update(['is_active' => false]);
        }
    }

    public function getProfile(): array
    {
        try {
            // Get the authenticated customer from the session/auth helper.
            $customer = $this->helper->isCustomerAuthenticated();

            if (!$customer) {
                return [
                    'success' => false,
                    'code' => 401,
                    'message' => 'Unauthenticated.',
                    'profile' => null,
                ];
            }

            // Get the full name.
            $fullName = trim((string) ($customer->full_name ?? ''));

            if ($fullName === '') {
                $fullName = trim((string) ($customer->name ?? ''));
            }

            // Split the name into first, second, and third names.
            $nameParts = preg_split('/\s+/u', $fullName, -1, PREG_SPLIT_NO_EMPTY) ?: [];

            $firstName = $nameParts[0] ?? '';
            $secondName = $nameParts[1] ?? '';
            $thirdName = count($nameParts) > 2
                ? implode(' ', array_slice($nameParts, 2))
                : '';

            $profile = [
                'username' => $customer->username ?? null,
                'full_name' => $fullName,
                'first_name' => $firstName,
                'second_name' => $secondName,
                'third_name' => $thirdName,
                'phone' => $customer->phone ?? null,
                'email' => $customer->email ?? null,
                'gender' => $customer->gender ?? null,
                'city' => $customer->city ?? null,
                'address' => $customer->address ?? null,
            ];

            return [
                'success' => true,
                'code' => 200,
                'message' => 'Profile retrieved successfully.',
                'profile' => $profile,
            ];
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'code' => 500,
                'message' => 'Unable to retrieve profile.',
                'profile' => null,
            ];
        }
    }

    public function updateProfile(array $data): array
    {
        try {
            // Identify the authenticated customer.
            $customer = $this->helper->isCustomerAuthenticated();

            if (!$customer) {
                return [
                    'success' => false,
                    'code' => 401,
                    'message' => 'Unauthenticated.',
                    'data' => null,
                ];
            }

            // Combine the name fields.
            $fullName = trim(implode(' ', array_filter([
                trim((string) ($data['first_name'] ?? '')),
                trim((string) ($data['second_name'] ?? '')),
                trim((string) ($data['third_name'] ?? '')),
            ], fn($name) => $name !== '')));

            // Update only the authenticated customer's profile.
            //  $customer->username = $data['username'];

            // Support either full_name or name as the stored name column.
            if (array_key_exists('full_name', $customer->getAttributes())) {
                $customer->full_name = $fullName;
            } elseif (array_key_exists('name', $customer->getAttributes())) {
                $customer->name = $fullName;
            } else {
                return [
                    'success' => false,
                    'code' => 500,
                    'message' => 'Customer name column was not found.',
                    'data' => null,
                ];
            }

            // Email is optional: a blank email is saved as NULL (several NULLs fit the unique index).
            $email = trim((string) ($data['email'] ?? ''));
            $email = $email !== '' ? $email : null;

            // Phone and email are unique: say which one is taken instead of failing with a 500.
            $takenField = match (true) {
                Customer::withTrashed()->where('phone', $data['phone'])->whereKeyNot($customer->id)->exists() => 'phone',
                $email !== null && Customer::withTrashed()->where('email', $email)->whereKeyNot($customer->id)->exists() => 'email',
                default => null,
            };

            if ($takenField !== null) {
                $isArabic = $this->customerPreferredLanguage($customer->id) === 'ar';
                $label = $takenField === 'phone'
                    ? ($isArabic ? 'رقم الهاتف' : 'phone number')
                    : ($isArabic ? 'البريد الإلكتروني' : 'email address');
                $message = $isArabic
                    ? "{$label} مستخدم في حساب آخر. يرجى استخدام قيمة أخرى."
                    : "This {$label} is already used by another account. Please use a different one.";

                return [
                    'success' => false,
                    'code' => 422,
                    'message' => $message,
                    'errors' => [$takenField => [$message]],
                    'data' => null,
                ];
            }

            $customer->phone = $data['phone'];
            $customer->email = $email;
            $customer->gender = $data['gender'] ?? null;
            $customer->city = $data['city'] ?? null;
            $customer->address = $data['address'] ?? null;
            // if (!empty($data['password'])) {
            //     $customer->password = Hash::make($data['password']);
            // }

            $customer->save();

            return [
                'success' => true,
                'code' => 200,
                'message' => 'Profile updated successfully.',
                'data' => [
                    // 'username' => $customer->username,
                    'full_name' => $fullName,
                    'first_name' => $data['first_name'],
                    'second_name' => $data['second_name'] ?? '',
                    'third_name' => $data['third_name'] ?? '',
                    'phone' => $customer->phone,
                    'email' => $customer->email,
                    'gender' => $customer->gender,
                    'city' => $customer->city,
                    'address' => $customer->address,
                ],
            ];
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'code' => 500,
                'message' => 'Unable to update profile. Please try again.',
                'data' => null,
            ];
        }
    }

    public function getCompanies(array $filters): array
    {
        try {

            $search = trim((string) ($filters['search'] ?? ''));
            $city = trim((string) ($filters['city'] ?? ''));
            $service = trim((string) ($filters['service'] ?? ''));
            $sort = (string) ($filters['sort'] ?? '');

            $perPage = (int) ($filters['per_page'] ?? 10);
            $perPage = max(1, min($perPage, 50));

            $page = (int) ($filters['page'] ?? 1);
            $page = max(1, $page);

            $query = $this->helper->visibleCompanies();

            if ($search !== '') {
                $query->where(function ($q) use ($search) {
                    $like = '%' . $search . '%';
                    $q->where('name', 'like', $like)
                        ->orWhere('city', 'like', $like)
                        ->orWhere('services', 'like', $like)
                        ->orWhere('ar_services', 'like', $like)
                        ->orWhere('description', 'like', $like)
                        ->orWhere('ar_description', 'like', $like);
                });
            }

            if ($city !== '') {
                $query->where('city', $city);
            }

            if ($service !== '') {
                $like = '%' . $service . '%';
                $query->where(function ($q) use ($like) {
                    $q->where('services', 'like', $like)
                        ->orWhere('ar_services', 'like', $like);
                });
            }

            // Average stars and count of visible ratings (read by transformCompany).
            $query->withAvg(['ratings as visible_rating' => fn($q) => $q->where('is_visible', true)], 'stars')
                ->withCount(['ratings as visible_reviews' => fn($q) => $q->where('is_visible', true)]);

            // Companies that often back out of accepted jobs are listed after the others
            // (not when sorting by name). See ProjectCancellation::FLAG_THRESHOLD.
            if ($sort !== 'name') {
                [$flaggedSql, $flaggedBindings] = ProjectCancellation::flaggedCompanySql();
                $query->orderByRaw($flaggedSql, $flaggedBindings);
            }

            if ($sort === 'name') {
                $query->orderBy('name');
            } elseif ($sort === 'rating') {
                // Highest rated first; unrated companies last, verified ones before the rest.
                $query->orderByRaw('visible_rating IS NULL')
                    ->orderByDesc('visible_rating')
                    ->orderByDesc('is_verified')
                    ->orderByDesc('created_at');
            } else {
                $query->orderByDesc('created_at');
            }

            $paginator = $query->paginate($perPage, ['*'], 'page', $page);

            $companies = [];



            foreach ($paginator->items() as $company) {
                $companyData = $this->helper->transformCompany($company);

                $companyData['description'] = $this->helper->plainText(
                    $company->description
                );

                $companyData['ar_description'] = $this->helper->plainText(
                    $company->ar_description
                );

                $companies[] = $companyData;
            }

            return [
                'success' => true,
                'code' => 200,
                'message' => 'Companies retrieved successfully.',
                'companies' => $companies,
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => max(1, $paginator->lastPage()),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ];
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'code' => 500,
                'message' => 'Unable to retrieve companies.',
            ];
        }
    }

    /** Same as getCompany(), looked up by the slug from a website "Open in App" link. */
    public function getCompanyBySlug(string $slug): array
    {
        $id = $this->helper->visibleCompanies()->where('slug', $slug)->value('id');

        if (!$id) {
            return [
                'success' => false,
                'code' => 404,
                'message' => 'Company not found.',
            ];
        }

        return $this->getCompany((int) $id);
    }

    public function getCompany(int $id): array
    {
        try {
            $company = $this->helper->visibleCompanies()->where('id', $id)->first();

            if (!$company) {
                return [
                    'success' => false,
                    'code' => 404,
                    'message' => 'Company not found.',
                ];
            }

            return [
                'success' => true,
                'code' => 200,
                'message' => 'Company retrieved successfully.',
                'company' => $this->helper->transformCompany($company, true),
            ];
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'code' => 500,
                'message' => 'Unable to retrieve company details.',
            ];
        }
    }

    public function getCities(): array
    {

        $cities = [
            'Khartoum' => 'الخرطوم',
            'Port Sudan' => 'بورتسودان',
            'Atbara' => 'عطبرة',
            'Wad Madani' => 'مدني',
            'Merowe' => 'مروي',
            'Kassala' => 'كسلا',
            'Al Qadarif' => 'القضارف',
            'Dongola' => 'دنقلا',
            'Halfa' => 'حلفا',
        ];

        $list = [];
        $id = 1;

        foreach ($cities as $name => $arName) {
            $list[] = [
                'id' => $id++,
                'name' => $name,
                'ar_name' => $arName,
            ];
        }

        return [
            'success' => true,
            'code' => 200,
            'message' => 'Cities retrieved successfully.',
            'cities' => $list,
        ];
    }

    public function getServices(): array
    {
        if (!$this->helper->isCustomerAuthenticated()) {
            return [
                'success' => false,
                'code' => 401,
                'message' => 'Unauthenticated.',
            ];
        }

        try {
            $companies = SolarCompany::query()
                ->where('is_active', 1)
                ->where('status', 'approved')
                ->where('is_verified', 1)
                ->get(['services', 'ar_services']);

            $cleanServices = function ($value): array {
                return collect(explode(',', (string) $value))
                    ->map(fn($service) => trim($service))
                    ->filter(fn($service) => $service !== ''
                        && !in_array(mb_strtolower($service), [
                            'none',
                            'null',
                            'n/a',
                            'na',
                            'لاتوجد',
                            'لا توجد',
                            'لا يوجد',
                        ], true))
                    ->unique(fn($service) => mb_strtolower($service))
                    ->values()
                    ->all();
            };

            $services = $cleanServices(
                $companies->pluck('services')->filter()->implode(',')
            );

            $servicesAr = $cleanServices(
                $companies->pluck('ar_services')->filter()->implode(',')
            );

            return [
                'success' => true,
                'code' => 200,
                'message' => 'Services retrieved successfully.',
                'data' => [
                    'services' => $services,
                    'services_ar' => $servicesAr,
                ],
            ];
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'code' => 500,
                'message' => 'Unable to retrieve services.',
                'data' => [
                    'services' => [],
                    'services_ar' => [],
                ],
            ];
        }
    }

    public function appliancesCalculator(): array
    {
        try {
            $groups = ApplianceGroup::query()
                ->with([
                    'appliances' => function ($query) {
                        $query->orderBy('sort_order')
                            ->orderBy('id');
                    },
                ])
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get();

            return [
                'success' => true,
                'code' => 200,
                'message' => 'Calculator appliances retrieved successfully.',
                'groups' => $groups,
            ];
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'code' => 500,
                'message' => 'Unable to retrieve calculator appliances.',
                'groups' => [],
            ];
        }
    }

    /**
     * Adds one row to the Terms acceptance log and keeps the latest on the customer.
     * Time, IP and device come from the server, not the phone. A failure is logged and
     * never stops the sign-in. $source: login | register.
     *
     * @param array{terms_version: string, lang: string, platform: ?string, app_version: ?string} $terms
     */
    private function recordTermsAcceptance(Customer $customer, array $terms, string $source): void
    {
        try {
            $acceptedAt = now();

            CustomerTermsAcceptance::create([
                'customer_id' => $customer->id,
                'terms_version' => $terms['terms_version'],
                'lang' => $terms['lang'] === 'ar' ? 'ar' : 'en',
                'source' => $source,
                'platform' => $terms['platform'] ?? null,
                'app_version' => $terms['app_version'] ?? null,
                'ip_address' => request()->ip(),
                'user_agent' => mb_substr((string) request()->userAgent(), 0, 255),
                'accepted_at' => $acceptedAt,
            ]);

            $customer->forceFill([
                'terms_accepted_version' => $terms['terms_version'],
                'terms_accepted_at' => $acceptedAt,
            ])->saveQuietly();
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * The load the customer calculated on the website before signing up, or null.
     * The app offers to open the calculator with it. See App\Support\CalculatorLoad.
     */
    public function getPendingLoad(): array
    {
        $customer = $this->helper->isCustomerAuthenticated();

        if (!$customer) {
            return ['success' => false, 'code' => 401, 'message' => 'Unauthenticated.', 'pending_load' => null];
        }

        $load = $customer->pending_load;

        return [
            'success' => true,
            'code' => 200,
            'message' => $load ? 'Pending load retrieved successfully.' : 'No pending load.',
            'pending_load' => is_array($load) && !empty($load['items']) ? $load : null,
        ];
    }

    /**
     * Clears the pending load. With an id, only when it is still that load, so a newer
     * one saved from the website in the meantime is kept. Nothing waiting is still success.
     */
    public function clearPendingLoad(?string $loadId = null): array
    {
        $customer = $this->helper->isCustomerAuthenticated();

        if (!$customer) {
            return ['success' => false, 'code' => 401, 'message' => 'Unauthenticated.'];
        }

        try {
            $current = $customer->pending_load;
            $matches = $loadId === null || ($current['id'] ?? null) === $loadId;

            if ($current !== null && $matches) {
                $customer->forceFill(['pending_load' => null])->save();
            }

            return [
                'success' => true,
                'code' => 200,
                'message' => $current !== null && !$matches
                    ? 'A newer load is waiting; it was kept.'
                    : 'Pending load cleared.',
            ];
        } catch (Throwable $e) {
            report($e);

            return ['success' => false, 'code' => 500, 'message' => 'Unable to clear the pending load.'];
        }
    }


    public function getCarousels(): array
    {
        if (!$this->helper->isCustomerAuthenticated()) {
            return [
                'success' => false,
                'code' => 401,
                'message' => 'Unauthenticated.',
            ];
        }

        try {
            $now = now();

            /** @var \Illuminate\Database\Eloquent\Collection<int, CompanyCarousel> $carouselRows */
            $carouselRows = CompanyCarousel::query()
                ->where('is_active', true)
                ->whereIn('platform', ['app', 'both'])

                // Carousel schedule
                ->where(function ($query) use ($now) {
                    $query->whereNull('starts_at')
                        ->orWhere('starts_at', '<=', $now);
                })
                ->where(function ($query) use ($now) {
                    $query->whereNull('ends_at')
                        ->orWhere('ends_at', '>=', $now);
                })

                // Only approved, verified, active companies
                ->whereHas('company', function ($query) {
                    $query->where('status', 'approved')
                        ->where('is_verified', true)
                        ->where('is_active', true)
                        ->where('on_app', true);
                })

                ->with('company')
                ->orderByDesc('is_sponsored')
                ->orderBy('sort_order')
                ->orderBy('id')
                // The admin chooses what shows with is_active and the schedule; this only guards the payload size.
                ->limit(30)
                ->get();

            $customer = $this->helper->isCustomerAuthenticated();
            $sponsoredLabel = $this->sponsoredLabel((int) $customer->id);

            AdTracker::views('carousel', $carouselRows->pluck('id')->all(), 'app', 'customer-' . $customer->id);

            $carousels = $carouselRows
                ->map(function (CompanyCarousel $carousel) use ($sponsoredLabel): array {
                    return [
                        'id' => (int) $carousel->id,
                        'is_sponsored' => (bool) $carousel->is_sponsored,
                        'sponsored_label' => $carousel->is_sponsored ? $sponsoredLabel : null,
                        'sort_order' => (int) $carousel->sort_order,
                        'interval_seconds' => (int) $carousel->interval_seconds,
                        'platform' => $carousel->platform,
                        'company' => $this->helper->transformCompany(
                            $carousel->company
                        ),
                    ];
                })
                ->values()
                ->all();

            return [
                'success' => true,
                'code' => 200,
                'message' => 'Carousels retrieved successfully.',
                'carousels' => $carousels,
            ];
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'code' => 500,
                'message' => 'Unable to retrieve carousels.',
                'carousels' => [],
            ];
        }
    }


    /**
     * Home screen slider (admin ads). Cached for a minute and cleared whenever an admin
     * changes a slide, so the frequent main-data call stays cheap. Schedules are
     * respected to within that minute.
     */
    /**
     * A legal page in one language: ?lang=en|ar when the app sends it, otherwise the
     * language saved with the customer's device. Empty table: the built-in text.
     */
    /** Public: the app shows the Terms before sign-in. A token, when sent, only picks the language. */
    public function getLegalPage(string $page, ?string $lang = null): array
    {
        try {
            if (!in_array($lang, ['en', 'ar'], true)) {
                $customer = $this->helper->isCustomerAuthenticated();
                $lang = $customer ? $this->customerPreferredLanguage($customer->id) : 'en';
            }
            $legal = app(MainRepository::class)->getLegalPage($page) ?? LegalDefaults::page($page);
            $header = $legal['header'];

            // Site paths such as /terms?lang=en cannot be opened from inside the app.
            $body = fn(LegalSection $block): string => preg_replace(
                '#href="/(?!/)#',
                'href="' . url('/') . '/',
                (string) $block->text('body', $lang)
            );

            return [
                'success' => true,
                'code' => 200,
                'message' => $lang === 'ar' ? 'تم جلب الصفحة بنجاح.' : 'Page retrieved successfully.',
                'page' => [
                    'key' => $page,
                    'lang' => $lang,
                    'label' => $header->text('eyebrow', $lang),
                    'title' => $header->text('title', $lang),
                    'intro' => $header->text('body', $lang),
                    'last_updated' => $header->last_updated?->toDateString(),
                    'url' => route(LegalSection::ROUTES[$page], ['lang' => $lang]),
                    'sections' => $legal['sections']->values()->map(fn(LegalSection $section, int $index): array => [
                        'number' => $index + 1,
                        'title' => $section->text('title', $lang),
                        'body' => $body($section),
                    ])->all(),
                    'contacts' => $legal['contacts']->values()->map(fn(LegalSection $contact): array => [
                        'title' => $contact->text('title', $lang),
                        'body' => $body($contact),
                    ])->all(),
                ],
            ];
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'code' => 500,
                'message' => 'Unable to load the page. Please try again later.',
            ];
        }
    }

    private function sponsoredLabel(int $customerId): string
    {
        return $this->customerPreferredLanguage($customerId) === 'ar' ? 'ممول' : 'Sponsored';
    }

    /** A tap on a carousel entry, or on a slider whose link opens a screen in the app. */
    public function recordAdClick(string $type, int $id): array
    {
        $exists = $type === 'slider'
            ? AppSlider::query()->whereKey($id)->exists()
            : CompanyCarousel::query()->whereKey($id)->exists();

        if (!$exists) {
            return ['success' => false, 'code' => 404, 'message' => 'Ad not found.'];
        }

        AdTracker::click($type, $id, 'app');

        return ['success' => true, 'code' => 200, 'message' => 'Click recorded.'];
    }

    public function getNotificationPreferences(): array
    {
        $customer = $this->helper->isCustomerAuthenticated();

        return [
            'sponsored_push_enabled' => (bool) ($customer->sponsored_push_enabled ?? true),
        ];
    }

    public function updateNotificationPreferences(bool $sponsoredPushEnabled): array
    {
        $customer = $this->helper->isCustomerAuthenticated();
        $customer->sponsored_push_enabled = $sponsoredPushEnabled;
        $customer->save();

        return $this->getNotificationPreferences();
    }

    /** @param string|null $placement Only slides for this Home placement; null = all placements. */
    public function getAppSliders(?string $placement = null): array
    {
        if (!$this->helper->isCustomerAuthenticated()) {
            return [
                'success' => false,
                'code' => 401,
                'message' => 'Unauthenticated.',
            ];
        }

        try {
            $rows = Cache::remember(AppSlider::CACHE_KEY, 60, fn() => AppSlider::currentlyVisible()
                ->whereIn('platform', ['app', 'both'])
                ->whereIn('placement', array_keys(AppSlider::PLACEMENTS))
                ->orderBy('sort_order')
                ->orderBy('id')
                ->limit(AppSlider::MAX_PER_PLACEMENT * count(AppSlider::PLACEMENTS))
                ->get([
                    'id',
                    'name',
                    'description_ar',
                    'description_en',
                    'image_path',
                    'image_width',
                    'image_height',
                    'link_url',
                    'placement',
                    'is_sponsored',
                    'interval_seconds',
                    'sort_order'
                ])
                ->toArray());

            // Up to 10 per placement, in display order.
            /** @var array<int, array<string, mixed>> $rows */
            $rows = collect($rows)
                ->when($placement !== null, fn($all) => $all->where('placement', $placement))
                ->groupBy('placement')
                ->flatMap(fn($group) => $group->take(AppSlider::MAX_PER_PLACEMENT))
                ->sortBy([['sort_order', 'asc'], ['id', 'asc']])
                ->values()
                ->all();

            $customer = $this->helper->isCustomerAuthenticated();
            $sponsoredLabel = $this->sponsoredLabel((int) $customer->id);

            AdTracker::views('slider', array_column($rows, 'id'), 'app', 'customer-' . $customer->id);

            // URLs are built per request so the cached rows don't pin one host name.
            $sliders = array_map(fn(array $row): array => [
                'id' => (int) $row['id'],
                'name' => $row['name'],
                'description_ar' => $row['description_ar'],
                'description_en' => $row['description_en'],
                'image_url' => asset($row['image_path']),
                'image_width' => $row['image_width'],
                'image_height' => $row['image_height'],
                'interval_seconds' => (int) $row['interval_seconds'],
                'placement' => $row['placement'],
                'has_link' => filled($row['link_url']),
                // Web links pass through the click counter; sunxfinder:// links are reported with POST /ad-click.
                'link_url' => filled($row['link_url']) && preg_match('#^https?://#i', $row['link_url'])
                    ? route('ad.click', ['type' => 'slider', 'id' => $row['id'], 'platform' => 'app'])
                    : $row['link_url'],
                'target_url' => $row['link_url'],
                'is_sponsored' => (bool) $row['is_sponsored'],
                'sponsored_label' => $row['is_sponsored'] ? $sponsoredLabel : null,
                'sort_order' => (int) $row['sort_order'],
            ], $rows);

            return [
                'success' => true,
                'code' => 200,
                'message' => 'Sliders retrieved successfully.',
                'sliders' => $sliders,
            ];
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'code' => 500,
                'message' => 'Unable to retrieve sliders.',
                'sliders' => [],
            ];
        }
    }

    /**
     * Admin show/hide switches for Home sections (Admin → Settings → App Home). All rows,
     * hidden ones included: the app needs is_visible false to hide a section.
     */
    public function getHomeSections(): array
    {
        if (!$this->helper->isCustomerAuthenticated()) {
            return [
                'success' => false,
                'code' => 401,
                'message' => 'Unauthenticated.',
            ];
        }

        try {
            $sections = Cache::remember(HomeSection::CACHE_KEY, 300, function (): array {
                /** @var \Illuminate\Database\Eloquent\Collection<int, HomeSection> $rows */
                $rows = HomeSection::query()->orderBy('sort_order')->orderBy('id')->get();

                return $rows->map(fn(HomeSection $section) => $section->toApiArray())->all();
            });

            return [
                'success' => true,
                'code' => 200,
                'message' => 'Home sections loaded.',
                'home_sections' => $sections,
            ];
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'code' => 500,
                'message' => 'Unable to retrieve home sections.',
                'home_sections' => [],
            ];
        }
    }

    public function storeQuote(array $data): array
    {

        $customer = $this->helper->isCustomerAuthenticated();

        if (!$customer) {
            return [
                'success' => false,
                'code' => 401,
                'message' => 'Unauthenticated.',
                'quote' => null,
            ];
        }

        // Verify the submitted customer ID against the authenticated customer.
        if (
            isset($data['customer_id']) &&
            (int) $data['customer_id'] !== (int) $customer->id
        ) {
            return [
                'success' => false,
                'code' => 403,
                'message' => 'The customer ID does not match the authenticated account.',
                'quote' => null,
            ];
        }

        // Always use the authenticated customer's ID.
        $data['customer_id'] = (int) $customer->id;

        $existingQuote = Quote::query()
            ->where('customer_id', $data['customer_id'])
            ->where('peak_load', $data['peak_load'])
            ->where('daily_load', $data['daily_load'])
            ->whereIn('status', ['pending', 'accepted'])
            ->first();

        if ($existingQuote) {
            return [
                'success' => false,
                'code' => 409,
                'message' => 'You have already submitted this quote.',
                'quote' => [
                    'id' => $existingQuote->id,
                    'customer_id' => $existingQuote->customer_id,
                    'company_id' => $existingQuote->company_id,
                    'quote_name' => $existingQuote->quote_name,
                    'service_needed' => $existingQuote->quote_name,
                    'estimated_load' => $existingQuote->estimated_load,
                    'peak_load' => $existingQuote->peak_load,
                    'daily_load' => $existingQuote->daily_load,
                    'message' => $existingQuote->message,
                    'status' => $existingQuote->status,
                    'created_at' => $existingQuote->created_at,
                ],
            ];
        }

        // Open = still pending, i.e. no offer accepted yet. Accepting an offer frees a slot.
        $maxOpenQuotes = Setting::maxOpenQuotesFor((int) $data['customer_id']);

        $openQuotes = Quote::query()
            ->where('customer_id', $data['customer_id'])
            ->where('status', 'pending')
            ->count();

        if ($openQuotes >= $maxOpenQuotes) {
            return [
                'success' => false,
                'code' => 422,
                'message' => "You can have up to {$maxOpenQuotes} open requests at a time. "
                    . 'Accept an offer or close a request to make room.',
                'quote' => null,
                'data' => [
                    'reason' => 'quote_limit_reached',
                    'max_open_quotes' => $maxOpenQuotes,
                ],
            ];
        }

        try {
            // Validate the target company when this is not an open quote.
            if ($data['company_id'] !== null) {
                $company = SolarCompany::query()
                    ->whereKey($data['company_id'])
                    ->where('status', 'approved')
                    ->where('is_verified', 1)
                    ->where('is_active', 1)
                    ->first();

                if (!$company) {
                    return [
                        'success' => false,
                        'code' => 422,
                        'message' => 'The selected company is unavailable.',
                        'quote' => null,
                    ];
                }

                // Hidden by the admin: older app versions may still show the button.
                if (!$company->showsQuoteInApp()) {
                    return [
                        'success' => false,
                        'code' => 422,
                        'message' => 'This company is not taking quote requests in the app right now.',
                        'quote' => null,
                        'data' => ['reason' => 'company_quotes_hidden'],
                    ];
                }
            }

            $quote = DB::transaction(function () use ($data) {
                $quote = new Quote();

                $quote->customer_id = $data['customer_id'];
                $quote->company_id = $data['company_id'];
                $quote->quote_name = $data['quote_name'];
                $quote->estimated_load = $data['estimated_load'];
                $quote->peak_load = $data['peak_load'];
                $quote->daily_load = $data['daily_load'];
                $quote->appliances_ids = ($data['appliances_ids'] ?? null) ?: null;
                $quote->message = $data['message'];
                $quote->status = 'pending';

                $quote->save();

                return $quote;
            });

            return [
                'success' => true,
                'code' => 201,
                'message' => 'Quote submitted successfully.',
                'quote' => [
                    'id' => $quote->id,
                    'customer_id' => $quote->customer_id,
                    'company_id' => $quote->company_id,
                    'quote_name' => $quote->quote_name,
                    'service_needed' => $quote->quote_name,
                    'estimated_load' => $quote->estimated_load,
                    'appliances_ids' => $quote->appliances_ids,
                    'message' => $quote->message,
                    'status' => $quote->status,
                    'created_at' => $quote->created_at,
                ],
            ];
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'code' => 500,
                'message' => 'Unable to submit quote. Please try again later.',
                'quote' => null,
            ];
        }
    }

    public function getMyQuotes(array $filters): array
    {
        try {
            // Authenticate the customer.
            $customer = $this->helper->isCustomerAuthenticated();

            if (!$customer) {
                return [
                    'success' => false,
                    'code' => 401,
                    'message' => 'Unauthenticated.',
                    'quotes' => [],
                    'meta' => null,
                ];
            }

            $search = trim((string) ($filters['search'] ?? ''));
            $lowPrice = trim((string) ($filters['low_price'] ?? ''));
            $sort = (string) ($filters['sort'] ?? '');

            $perPage = (int) ($filters['per_page'] ?? 10);
            $perPage = max(1, min($perPage, 50));

            $page = max(1, (int) ($filters['page'] ?? 1));

            $customerId = $customer->id;

            // Build the query for this customer only.
            $query = Quote::query()
                ->where('customer_id', $customerId)
                ->whereNotIn('id', ArchivedItem::query()
                    ->where('customer_id', $customerId)
                    ->where('type', 'requestd_quote')
                    ->select('item_id'))
                ->with([
                    'companyQuotations' => function ($offerQuery) {
                        $offerQuery
                            ->with(['company', 'invoice'])
                            ->where('status', '!=', 'withdrawn');
                    },

                    // Include the project associated with this quote.
                    'project' => function ($projectQuery) {
                        $projectQuery->select([
                            'id',
                            'quote_id',
                            'customer_id',
                            'company_id',
                            'status',
                            'progress_percent',
                            'accepted_at',
                            'started_at',
                            'completed_at',
                            'handover_requested_at',
                            'handover_confirmed_at',
                            'handover_confirmed_by',
                            'handover_problem_at',
                        ]);
                    },

                    // The customer's own rating, so the app hides "Rate Company" once rated.
                    'rating:id,quote_id,customer_id,stars',

                    // A company that left after acceptance, and a new price waiting for an answer.
                    'latestWithdrawal.company:id,name',
                    'pendingPriceChange.company:id,name',
                ]);

            // Search quote fields.
            if ($search !== '') {
                $query->where(function ($q) use ($search) {
                    $q->where('quote_name', 'like', '%' . $search . '%')
                        ->orWhere('estimated_load', 'like', '%' . $search . '%')
                        ->orWhere('message', 'like', '%' . $search . '%');
                });
            }

            // Filter quotes that have at least one offer at or below this price.
            if ($lowPrice !== '' && is_numeric($lowPrice) && (float) $lowPrice >= 0) {
                $query->whereHas('companyQuotations', function ($offerQuery) use ($lowPrice) {
                    $offerQuery
                        ->where('status', '!=', 'withdrawn')
                        ->where('price', '<=', (float) $lowPrice);
                });
            }

            // Sort quote requests.
            switch ($sort) {
                case 'oldest':
                    $query->orderBy('created_at')->orderBy('id');
                    break;

                case 'newest':
                default:
                    $query->orderByDesc('created_at')->orderByDesc('id');
                    break;
            }

            // Paginate in the database instead of loading every quote.
            $paginator = $query->paginate(
                $perPage,
                ['*'],
                'page',
                $page
            );

            /** @var \Illuminate\Support\Collection<int, Quote> $quoteRows */
            $quoteRows = $paginator->getCollection();

            // Average stars per company on this page, in one query.
            $companyRatings = $this->companyRatingSummaries(
                $quoteRows->flatMap(fn(Quote $quote) => $quote->companyQuotations->pluck('company_id'))
                    ->filter()
                    ->unique()
                    ->values()
                    ->all()
            );

            // Build the API response.
            $quotes = $quoteRows
                ->map(function (Quote $quote) use ($companyRatings, $customerId) {
                    $ownRating = $quote->rating && (int) $quote->rating->customer_id === (int) $customerId
                        ? $quote->rating
                        : null;

                    return [
                        'id' => $quote->id,
                        'reference' => '#Q-' . str_pad(
                            (string) $quote->id,
                            5,
                            '0',
                            STR_PAD_LEFT
                        ),
                        'quote_name' => $quote->quote_name,
                        // Kept for app builds that still read the old key.
                        'service_needed' => $quote->quote_name,
                        'customer_rating' => $ownRating?->stars,
                        'estimated_load' => $quote->estimated_load,
                        'daily_load' => $quote->daily_load,
                        'peak_load' => $quote->peak_load,
                        'appliances_ids' => $quote->appliances_ids,
                        'message' => $quote->message,
                        // Set when the request came from accepting a company package offer.
                        'package_offer_id' => $quote->package_offer_id !== null ? (int) $quote->package_offer_id : null,

                        // Overall customer quote-request status.
                        'status' => $quote->status,
                        // The app uses this to allow deletion only when no project exists or it is complete.
                        'offer_status' => $quote->project?->status,

                        'created_at' => $quote->created_at?->toISOString(),
                        'updated_at' => $quote->updated_at?->toISOString(),

                        // Associated project and its current status.
                        'project_id' => $quote->project?->id,
                        'project_status' => $quote->project?->status,
                        'project_progress_percent' => $quote->project
                            ? (int) $quote->project->progress_percent
                            : 0,

                        'project_accepted_at' => $quote->project?->accepted_at?->toISOString(),
                        'project_started_at' => $quote->project?->started_at?->toISOString(),
                        'project_completed_at' => $quote->project?->completed_at?->toISOString(),
                        // Company finished (status handover_pending) / customer confirmed (completed).
                        'project_handover_requested_at' => $quote->project?->handover_requested_at?->toISOString(),
                        'project_handover_confirmed_at' => $quote->project?->handover_confirmed_at?->toISOString(),
                        // When a waiting handover is confirmed automatically (only while handover_pending).
                        'project_handover_auto_confirm_at' => $quote->project?->handoverAutoConfirmAt()?->toISOString(),
                        // "customer" or "auto" once completed.
                        'project_handover_confirmed_by' => $quote->project?->handover_confirmed_by,
                        // Last "Report a problem" from the customer.
                        'project_handover_problem_at' => $quote->project?->handover_problem_at?->toISOString(),

                        // The chosen company left and the request is open again (only while it is pending).
                        'company_withdrawal' => $quote->status === 'pending' && $quote->latestWithdrawal
                            ? $this->formatCompanyWithdrawal($quote->latestWithdrawal)
                            : null,
                        // The company asks for a new price on the accepted offer; the customer accepts or declines.
                        'price_change' => $quote->pendingPriceChange?->toApi(),

                        // Individual company offers and their statuses.
                        'offers' => $quote->companyQuotations
                            ->map(function ($offer) use ($companyRatings) {
                                $summary = $companyRatings[(int) $offer->company_id] ?? null;

                                return [
                                    'id' => $offer->id,
                                    'company_id' => $offer->company?->id,
                                    'company_name' => $offer->company?->name,
                                    'company_logo' => $offer->company?->logo_path,
                                    // Null until the company has at least one rating.
                                    'company_rating' => $summary['rating'] ?? null,
                                    'company_reviews' => $summary['reviews'] ?? 0,
                                    'price' => (float) $offer->price,
                                    'currency' => $offer->currency,
                                    'message' => $offer->message,
                                    'ar_message' => $offer->ar_message,
                                    // Warranty and terms: structured values, plus ready-to-show lines.
                                    // Both null / [] when the company gave none.
                                    'terms' => $offer->terms,
                                    'terms_display' => $offer->termLines(),
                                    'valid_until' => $offer->validUntil()?->toDateString(),
                                    'status' => $offer->status,
                                    'created_at' => $offer->created_at?->toISOString(),
                                    // Line items and totals for the offer details screen.
                                    ...$this->formatOfferBreakdown($offer),
                                    // Null when the company did not attach an invoice.
                                    'invoice' => $this->formatOfferInvoice($offer->invoice),
                                ];
                            })
                            ->values(),
                    ];
                })
                ->values();

            return [
                'success' => true,
                'code' => 200,
                'message' => 'Quote requests retrieved successfully.',
                'quotes' => $quotes,
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => max(1, $paginator->lastPage()),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ];
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'code' => 500,
                'message' => 'Unable to retrieve quote requests.',
                'quotes' => [],
                'meta' => null,
            ];
        }
    }

    /**
     * An offer without an invoice has no line items, so its subtotal
     * and total are the offer price and the other amounts are null.
     */
    private function formatCompanyWithdrawal(ProjectCancellation $withdrawal): array
    {
        return [
            'company_id' => (int) $withdrawal->company_id,
            'company_name' => $withdrawal->company?->name,
            'reason' => $withdrawal->reason,
            'reason_label_en' => $withdrawal->reasonText('en'),
            'reason_label_ar' => $withdrawal->reasonText('ar'),
            'withdrawn_at' => ($withdrawal->decided_at ?? $withdrawal->created_at)?->toISOString(),
            // Other companies' offers that came back and can be accepted now.
            'reopened_offers' => (int) $withdrawal->reopened_offers,
        ];
    }

    private function formatOfferBreakdown(CompanyQuotation $offer): array
    {
        $invoice = $offer->invoice;

        $items = $invoice?->items ?? [];
        $products = $this->itemProducts($items);

        return [
            'items' => collect($items)
                ->map(fn(array $item) => [
                    'description' => $item['description'] ?? '',
                    'ar_description' => $item['ar_description'] ?? null,
                    'quantity' => (float) ($item['quantity'] ?? 0),
                    'unit_price' => number_format((float) ($item['unit_price'] ?? 0), 2, '.', ''),
                    'line_total' => number_format((float) ($item['total'] ?? 0), 2, '.', ''),
                    // Set when the company picked the line from its products.
                    'type' => $item['type'] ?? null,
                    'product' => $products[(int) ($item['product_id'] ?? 0)] ?? null,
                ])
                ->values(),
            'subtotal' => $invoice?->subtotal ?? $offer->price,
            'discount' => $invoice?->discount,
            'tax_percent' => $invoice ? rtrim(rtrim($invoice->tax_rate, '0'), '.') : null,
            'tax' => $invoice?->tax,
            'shipping' => $invoice?->shipping,
            'total' => $offer->price,
            // Set when the customer accepted a new price after the invoice was made: the
            // difference between the total and the invoice lines (e.g. "150000.00" or "-20000.00").
            'adjustment' => $this->offerAdjustment($offer),
        ];
    }

    private function offerAdjustment(CompanyQuotation $offer): ?string
    {
        $invoice = $offer->invoice;

        if (!$invoice) {
            return null;
        }

        $linesTotal = (float) $invoice->subtotal - (float) $invoice->discount + (float) $invoice->tax + (float) $invoice->shipping;
        $difference = round((float) $offer->price - $linesTotal, 2);

        return abs($difference) >= 0.01 ? number_format($difference, 2, '.', '') : null;
    }

    private function formatOfferInvoice(?Invoice $invoice): ?array
    {
        if (!$invoice) {
            return null;
        }

        return [
            'id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'invoice_date' => $invoice->invoice_date
                ? Carbon::parse($invoice->invoice_date)->toDateString()
                : null,
            'payment_terms' => $invoice->payment_terms,
            'payment_instructions' => $invoice->payment_instructions,
            'currency' => $invoice->currency,
            'company' => $invoice->company_details,
            'customer' => $invoice->customer_details,
            'items' => $invoice->items,
            'subtotal' => (float) $invoice->subtotal,
            'discount' => (float) $invoice->discount,
            'subtotal_less_discount' => $invoice->subtotal_less_discount,
            'tax_rate' => (float) $invoice->tax_rate,
            'tax' => (float) $invoice->tax,
            'shipping' => (float) $invoice->shipping,
            'balance_due' => (float) $invoice->balance_due,
            'created_at' => $invoice->created_at?->toISOString(),
            'updated_at' => $invoice->updated_at?->toISOString(),
        ];
    }

    public function archiveQuote(array $data): array
    {
        $lang = 'en';

        try {
            $customer = $this->helper->isCustomerAuthenticated();

            if (!$customer) {
                return [
                    'success' => false,
                    'code' => 401,
                    'message' => 'Unauthenticated.',
                ];
            }

            $lang = $this->customerPreferredLanguage($customer->id);

            $quote = Quote::query()
                ->with('project')
                ->where('customer_id', $customer->id)
                ->whereKey($data['quote_id'])
                ->first();

            if (!$quote) {
                return [
                    'success' => false,
                    'code' => 404,
                    'message' => $lang === 'ar'
                        ? 'طلب عرض السعر غير موجود.'
                        : 'Quote request not found.',
                ];
            }

            if ($quote->project && $quote->project->status !== 'completed') {
                return [
                    'success' => false,
                    'code' => 409,
                    'message' => $lang === 'ar'
                        ? 'لا يمكن أرشفة طلب عرض السعر أثناء وجود مشروع نشط مرتبط به.'
                        : 'This quote cannot be archived while its project is active.',
                ];
            }

            $this->helper->archiveQuoteAndRelated($quote, $customer->id, 'app');

            return [
                'success' => true,
                'code' => 200,
                'message' => $lang === 'ar'
                    ? 'تمت أرشفة طلب عرض السعر بنجاح.'
                    : 'Quote request archived successfully.',
            ];
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'code' => 500,
                'message' => $lang === 'ar'
                    ? 'تعذر أرشفة طلب عرض السعر. يرجى المحاولة مرة أخرى.'
                    : 'Unable to archive this quote request. Please try again.',
            ];
        }
    }

    /**
     * POST /quote-complete: the customer confirms the "Customer handover" step.
     * Allowed only after the company has completed every installation step; it then
     * completes the handover, the project (locked) and the quote, and emails the company.
     * Calling it again on a completed project returns the same 200 body.
     */
    public function completeQuote(array $data): array
    {
        $lang = 'en';

        try {
            $customer = $this->helper->isCustomerAuthenticated();

            if (!$customer) {
                return ['success' => false, 'code' => 401, 'message' => 'Unauthenticated.'];
            }

            $lang = $this->customerPreferredLanguage($customer->id);
            $say = fn(string $en, string $ar) => $lang === 'ar' ? $ar : $en;

            $result = DB::transaction(function () use ($data, $customer, $say) {
                // Someone else's quote is "not found", never "forbidden".
                $quote = Quote::query()
                    ->where('customer_id', $customer->id)
                    ->whereKey($data['quote_id'])
                    ->lockForUpdate()
                    ->first();

                if (!$quote) {
                    return ['success' => false, 'code' => 404, 'message' => $say('Quote request not found.', 'طلب عرض السعر غير موجود.')];
                }

                $offer = CompanyQuotation::query()
                    ->where('quote_id', $quote->id)
                    ->where('status', 'selected')
                    ->first();

                $project = $offer
                    ? Project::query()->where('quote_id', $quote->id)->lockForUpdate()->first()
                    : null;

                if (!$offer || !$project) {
                    return [
                        'success' => false,
                        'code' => 422,
                        'reason' => 'no_accepted_offer',
                        'message' => $say(
                            'You can confirm completion only after accepting an offer on this request.',
                            'يمكنك تأكيد الاكتمال فقط بعد قبول عرض على هذا الطلب.'
                        ),
                    ];
                }

                $done = fn(bool $newlyCompleted) => [
                    'success' => true,
                    'code' => 200,
                    'message' => $say('Handover confirmed.', 'تم تأكيد الاستلام.'),
                    'newly_completed' => $newlyCompleted,
                    'offer_id' => (int) $offer->id,
                    'project_id' => (int) $project->id,
                    'data' => ['quote_id' => (int) $quote->id, 'quote_status' => 'completed'],
                ];

                // Already confirmed (an earlier call): safe to repeat.
                if ($project->status === Project::COMPLETED) {
                    if ($quote->status !== 'completed') {
                        $quote->status = 'completed';
                        $quote->save();
                    }

                    return $done(false);
                }

                // Only after the company finished the job (all steps and the handover step done).
                if ($project->status !== Project::HANDOVER_PENDING) {
                    return [
                        'success' => false,
                        'code' => 422,
                        'reason' => 'installation_not_finished',
                        'message' => $say(
                            'The company has not finished the installation yet. You can confirm once the company marks it as finished.',
                            'لم تنتهِ الشركة من التركيب بعد. يمكنك التأكيد بعد أن تعلن الشركة انتهاء العمل.'
                        ),
                    ];
                }

                // Completes project and request, counts the project, emails the company after commit.
                ProjectHandover::confirm($project, $quote, Project::CONFIRMED_BY_CUSTOMER, (int) $customer->id);

                return $done(true);
            });

            if (($result['newly_completed'] ?? false) === true) {
                ActivityLogger::log('project_completed', 'Customer confirmed the handover in the app', $customer, [
                    'quote_id' => $result['data']['quote_id'],
                    'project_id' => $result['project_id'],
                ], ActivityLogger::actorFor($customer), 'projects');
            }

            return $result;
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'code' => 500,
                'message' => $lang === 'ar'
                    ? 'تعذّر تأكيد الاكتمال. يرجى المحاولة مرة أخرى.'
                    : 'Unable to confirm completion. Please try again.',
            ];
        }
    }

    /**
     * POST /handover-problem {quote_id, message}: instead of confirming, the customer reports
     * a problem. The project goes back to in_progress, the company is emailed, and a complaint
     * is opened so SunXFinder can follow it up.
     */
    public function reportHandoverProblem(array $data): array
    {
        $lang = 'en';

        try {
            $customer = $this->helper->isCustomerAuthenticated();

            if (!$customer) {
                return ['success' => false, 'code' => 401, 'message' => 'Unauthenticated.'];
            }

            $lang = $this->customerPreferredLanguage($customer->id);
            $say = fn(string $en, string $ar) => $lang === 'ar' ? $ar : $en;
            $message = trim((string) $data['message']);

            $result = DB::transaction(function () use ($data, $customer, $say, $message) {
                $quote = Quote::query()
                    ->where('customer_id', $customer->id)
                    ->whereKey($data['quote_id'])
                    ->lockForUpdate()
                    ->first();

                if (!$quote) {
                    return ['success' => false, 'code' => 404, 'message' => $say('Quote request not found.', 'طلب عرض السعر غير موجود.')];
                }

                $project = Project::query()->where('quote_id', $quote->id)->lockForUpdate()->first();

                if (!$project || $project->status !== Project::HANDOVER_PENDING) {
                    return [
                        'success' => false,
                        'code' => 422,
                        'reason' => 'not_waiting_confirmation',
                        'message' => $say(
                            'You can report a problem only while the company is waiting for you to confirm the handover.',
                            'يمكنك الإبلاغ عن مشكلة فقط عندما تنتظر الشركة تأكيدك للاستلام.'
                        ),
                    ];
                }

                ProjectHandover::reportProblem($project, (int) $customer->id, $message);

                // Also a complaint, so the SunXFinder team sees it in Admin → Complaints.
                $complaint = CustomerComplaint::query()->create([
                    'customer_id' => $customer->id,
                    'company_id' => $project->company_id,
                    'category' => 'service_issue',
                    'description' => 'Handover problem on request #Q-' . str_pad((string) $quote->id, 5, '0', STR_PAD_LEFT) . ': ' . $message,
                    'status' => 'pending',
                    'company_notified_at' => now(),
                ]);

                return [
                    'success' => true,
                    'code' => 200,
                    'message' => $say(
                        'Thank you. We told the company about the problem. The project is back in progress until they fix it.',
                        'شكرًا لك. أبلغنا الشركة بالمشكلة. عاد المشروع إلى قيد التنفيذ حتى تقوم بحلها.'
                    ),
                    'project_id' => (int) $project->id,
                    'data' => [
                        'quote_id' => (int) $quote->id,
                        'quote_status' => $quote->status,
                        'project_id' => (int) $project->id,
                        'project_status' => $project->status,
                        'complaint_id' => (int) $complaint->id,
                    ],
                ];
            });

            if ($result['success'] ?? false) {
                ActivityLogger::log('handover_problem', 'Customer reported a problem instead of confirming the handover', $customer, [
                    'quote_id' => $result['data']['quote_id'],
                    'project_id' => $result['project_id'],
                ], ActivityLogger::actorFor($customer), 'projects');
            }

            return $result;
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'code' => 500,
                'message' => $lang === 'ar'
                    ? 'تعذّر إرسال البلاغ. يرجى المحاولة مرة أخرى.'
                    : 'Unable to report the problem. Please try again.',
            ];
        }
    }

    public function acceptOffer(array $data): array
    {
        try {
            // Identify the authenticated customer.
            $customer = $this->helper->isCustomerAuthenticated();

            if (!$customer) {
                return [
                    'success' => false,
                    'code' => 401,
                    'message' => 'Unauthenticated.',
                    'data' => null,
                ];
            }

            return DB::transaction(function () use ($data, $customer) {

                // Lock the quote while processing acceptance.
                $quote = Quote::query()
                    ->where('id', $data['quote_id'])
                    ->where('customer_id', $customer->id)
                    ->lockForUpdate()
                    ->first();

                if (!$quote) {
                    return [
                        'success' => false,
                        'code' => 404,
                        'message' => 'Quote request not found.',
                        'data' => null,
                    ];
                }

                // Lock and verify the selected offer.
                $offer = CompanyQuotation::query()
                    ->where('id', $data['offer_id'])
                    ->where('quote_id', $data['quote_id'])
                    ->where('company_id', $data['company_id'])
                    ->where('customer_id', $customer->id)
                    ->lockForUpdate()
                    ->first();

                if (!$offer) {
                    return [
                        'success' => false,
                        'code' => 404,
                        'message' => 'The selected offer was not found for this quote and company.',
                        'data' => null,
                    ];
                }

                if (in_array($quote->status, ['accepted', 'completed', 'cancelled', 'rejected'], true)) {
                    return [
                        'success' => false,
                        'code' => 409,
                        'message' => 'This quote request can no longer accept offers.',
                        'data' => null,
                    ];
                }

                // Only submitted offers can be accepted.
                if ($offer->status !== 'submitted') {
                    return [
                        'success' => false,
                        'code' => 409,
                        'message' => 'This offer is no longer available for acceptance.',
                        'data' => null,
                    ];
                }

                // Past its validity the price may no longer hold: the company renews it by editing the offer.
                $validUntil = $offer->validUntil();

                if ($validUntil && now()->startOfDay()->gt($validUntil)) {
                    $ar = $this->customerPreferredLanguage((int) $customer->id) === 'ar';

                    return [
                        'success' => false,
                        'code' => 409,
                        'message' => $ar
                            ? 'انتهت صلاحية هذا العرض. اطلب من الشركة تحديثه، أو اختر عرضاً آخر.'
                            : 'This offer has expired. Ask the company to renew it, or choose another offer.',
                        'data' => [
                            'reason' => 'offer_expired',
                            'valid_until' => $validUntil->toDateString(),
                        ],
                    ];
                }

                // Select the accepted offer.
                CompanyQuotation::query()
                    ->where('quote_id', $quote->id)
                    ->where('id', $offer->id)
                    ->update([
                        'status' => 'selected',
                        'updated_at' => now(),
                    ]);

                // Mark other submitted offers as not selected.
                // Preserve offers already withdrawn.
                CompanyQuotation::query()
                    ->where('quote_id', $quote->id)
                    ->where('id', '!=', $offer->id)
                    ->where('status', 'submitted')
                    ->update([
                        'status' => 'not_selected',
                        'updated_at' => now(),
                    ]);

                // Update the original quote request.
                $quote->company_id = $offer->company_id;
                $quote->status = 'accepted';
                $quote->save();

                [$project, $milestonesCreated] = $this->createAcceptedProject(
                    $quote,
                    $offer,
                    (int) $customer->id,
                    'The customer accepted the offer. The project is ready for preparation.'
                );

                // Email the company that its offer was accepted (queued until commit).
                SendCompanyOfferDecisionEmail::dispatch($offer->id, CompanyOfferDecisionMail::ACCEPTED);

                return [
                    'success' => true,
                    'code' => 200,
                    'message' => 'Offer accepted successfully and project created.',
                    'data' => [

                        'quote_id' => (int) $quote->id,
                        'offer_id' => (int) $offer->id,
                        'company_id' => (int) $offer->company_id,
                        'project_id' => (int) $project->id,
                        'offer_status' => 'selected',
                        'quote_status' => 'accepted',
                        'project_status' => 'accepted',
                        'progress_percent' => 0,
                        'milestones_created' => $milestonesCreated,
                    ],
                ];
            });
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'code' => 500,
                'message' => 'Unable to accept the offer. Please try again.',
                'data' => null,
            ];
        }
    }

    /**
     * Project for an accepted offer, waiting to start: the default installation checklist
     * and the first update the customer sees. Call inside the acceptance transaction.
     *
     * @return array{0: Project, 1: int} the project and how many milestones were created
     */
    private function createAcceptedProject(Quote $quote, CompanyQuotation $offer, int $customerId, string $message): array
    {
        $project = Project::query()->create([
            'quote_id' => $quote->id,
            'company_quotation_id' => $offer->id,
            'customer_id' => $customerId,
            'company_id' => $offer->company_id,
            'status' => 'accepted',
            'progress_percent' => 0,
            'accepted_at' => now(),
        ]);

        // Create the default installation checklist.
        $milestones = [
            [
                'title' => 'Site inspection',
                'description' => 'Visit the customer site and confirm installation details.',
                'sort_order' => 1,
            ],
            [
                'title' => 'Equipment procurement',
                'description' => 'Order and receive solar panels, inverter, and batteries.',
                'sort_order' => 2,
            ],
            [
                'title' => 'Installation & wiring',
                'description' => 'Install solar panels, inverter, and complete wiring.',
                'sort_order' => 3,
            ],
            [
                'title' => 'System testing',
                'description' => 'Test system performance and safety.',
                'sort_order' => 4,
            ],
            [
                'title' => 'Customer handover',
                'description' => 'Explain system operation and hand over to the customer.',
                'sort_order' => 5,
            ],
        ];

        foreach ($milestones as $milestone) {
            ProjectMilestone::query()->create([
                'project_id' => $project->id,
                'title' => $milestone['title'],
                'description' => $milestone['description'],
                'status' => 'pending',
                'sort_order' => $milestone['sort_order'],
            ]);
        }

        // Record the initial project activity.
        ProjectUpdate::query()->create([
            'project_id' => $project->id,
            'updated_by_type' => 'customer',
            'updated_by_id' => $customerId,
            'old_status' => null,
            'new_status' => 'accepted',
            'progress_percent' => 0,
            'message' => $message,
            'visible_to_customer' => true,
        ]);

        return [$project, count($milestones)];
    }

    public function rejectOffer(array $data): array
    {
        try {
            // Identify the authenticated customer.
            $customer = $this->helper->isCustomerAuthenticated();

            if (!$customer) {
                return [
                    'success' => false,
                    'code' => 401,
                    'message' => 'Unauthenticated.',
                    'data' => null,
                ];
            }

            $offer = CompanyQuotation::query()
                ->where('id', $data['offer_id'])
                ->where('quote_id', $data['quote_id'])
                ->where('company_id', $data['company_id'])
                ->whereHas('quote', function ($query) use ($customer) {
                    $query->where('customer_id', $customer->id);
                })
                ->where('status', 'submitted')
                ->first();

            if (!$offer) {
                return [
                    'success' => false,
                    'code' => 404,
                    'message' => 'Offer not found, cannot be rejected.',
                    'data' => null,
                ];
            }

            $offer->status = 'withdrawn';
            $offer->save();

            // Email the company that its offer was rejected.
            SendCompanyOfferDecisionEmail::dispatch($offer->id, CompanyOfferDecisionMail::REJECTED);

            return [
                'success' => true,
                'code' => 200,
                'message' => 'Offer rejected successfully.',
                'data' => [
                    'offer_id' => $offer->id,
                    'quote_id' => $offer->quote_id,
                    'company_id' => $offer->company_id,
                    'status' => $offer->status,
                ],
            ];
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'code' => 500,
                'message' => 'Unable to reject the offer. Please try again.',
                'data' => null,
            ];
        }
    }

    /**
     * POST /price-changes/{id}/accept: the customer agrees to the company's new price.
     * The offer gets the new price (commission on the same terms) and the project carries on.
     */
    public function acceptPriceChange(int $changeId): array
    {
        return $this->answerPriceChange($changeId, true);
    }

    /**
     * POST /price-changes/{id}/decline: the customer keeps looking. The deal with this company
     * ends (not counted against it) and the request opens again for other offers.
     */
    public function declinePriceChange(int $changeId): array
    {
        return $this->answerPriceChange($changeId, false);
    }

    private function answerPriceChange(int $changeId, bool $accept): array
    {
        $lang = 'en';

        try {
            $customer = $this->helper->isCustomerAuthenticated();

            if (!$customer) {
                return ['success' => false, 'code' => 401, 'message' => 'Unauthenticated.'];
            }

            $customerId = (int) $customer->id;
            $lang = $this->customerPreferredLanguage($customerId);
            $say = fn(string $en, string $ar) => $lang === 'ar' ? $ar : $en;
            $reopenedIds = [];

            $result = DB::transaction(function () use ($changeId, $customerId, $accept, $say, &$reopenedIds) {
                $change = OfferPriceChange::query()
                    ->whereKey($changeId)
                    ->where('customer_id', $customerId)
                    ->lockForUpdate()
                    ->first();

                if (!$change) {
                    return ['success' => false, 'code' => 404, 'message' => $say('Price change not found.', 'طلب تعديل السعر غير موجود.')];
                }

                $project = Project::query()->whereKey($change->project_id)->lockForUpdate()->first();

                if ($change->status !== OfferPriceChange::PENDING || !$project || $project->status !== Project::ACCEPTED) {
                    return [
                        'success' => false,
                        'code' => 422,
                        'reason' => 'price_change_closed',
                        'message' => $say(
                            'This price change is no longer waiting for your answer.',
                            'لم يعد طلب تعديل السعر هذا بانتظار ردك.'
                        ),
                    ];
                }

                $change->status = $accept ? OfferPriceChange::ACCEPTED : OfferPriceChange::DECLINED;
                $change->responded_at = now();
                $change->save();

                if ($accept) {
                    $offer = CompanyQuotation::query()->whereKey($change->company_quotation_id)->lockForUpdate()->firstOrFail();
                    OfferWithdrawal::applyPriceChange($offer, $change);

                    ProjectUpdate::query()->create([
                        'project_id' => $project->id,
                        'updated_by_type' => 'customer',
                        'updated_by_id' => $customerId,
                        'old_status' => $project->status,
                        'new_status' => $project->status,
                        'progress_percent' => (int) $project->progress_percent,
                        'message' => 'The customer accepted the new price: ' . number_format((float) $change->old_price)
                            . ' → ' . number_format((float) $change->new_price) . ' ' . $change->currency . '.',
                        'visible_to_customer' => true,
                    ]);

                    return [
                        'success' => true,
                        'code' => 200,
                        'message' => $say('New price accepted. The company can now start the installation.', 'تم قبول السعر الجديد. يمكن للشركة الآن بدء التركيب.'),
                        'change' => $change,
                        'data' => [
                            'price_change_id' => (int) $change->id,
                            'quote_id' => (int) $change->quote_id,
                            'offer_id' => (int) $offer->id,
                            'price' => (float) $offer->price,
                            'currency' => $offer->currency,
                            'quote_status' => 'accepted',
                            'project_id' => (int) $project->id,
                            'project_status' => $project->status,
                        ],
                    ];
                }

                // Declined: the customer chose to look elsewhere. Not the company's fault.
                $cancellation = new ProjectCancellation([
                    'project_id' => $project->id,
                    'quote_id' => $project->quote_id,
                    'company_quotation_id' => $project->company_quotation_id,
                    'company_id' => $project->company_id,
                    'customer_id' => $customerId,
                    'stage' => $project->status,
                    'progress_percent' => (int) $project->progress_percent,
                    'reason' => ProjectCancellation::REASON_PRICE_DECLINED,
                    'note' => 'Proposed ' . number_format((float) $change->new_price) . ' ' . $change->currency
                        . ' instead of ' . number_format((float) $change->old_price) . '.',
                    'status' => ProjectCancellation::WITHDRAWN,
                    'counts_against_company' => false,
                    'decided_at' => now(),
                ]);
                $cancellation->save();

                $reopenedIds = OfferWithdrawal::endDeal($project, $cancellation, 'customer', $customerId);

                return [
                    'success' => true,
                    'code' => 200,
                    'message' => $say(
                        'You declined the new price. Your request is open again, so you can choose another offer.',
                        'رفضت السعر الجديد. أصبح طلبك مفتوحاً من جديد، ويمكنك اختيار عرض آخر.'
                    ),
                    'change' => $change,
                    'cancellation' => $cancellation,
                    'data' => [
                        'price_change_id' => (int) $change->id,
                        'quote_id' => (int) $change->quote_id,
                        'quote_status' => 'pending',
                        'project_id' => null,
                        'project_status' => null,
                        'reopened_offers' => count($reopenedIds),
                    ],
                ];
            });

            if (!($result['success'] ?? false)) {
                return $result;
            }

            /** @var OfferPriceChange $change */
            $change = $result['change'];
            $money = fn($value) => number_format((float) $value) . ' ' . $change->currency;

            if ($accept) {
                SendCompanyOfferDecisionEmail::dispatch((int) $change->company_quotation_id, CompanyOfferDecisionMail::PRICE_ACCEPTED, [
                    'oldPrice' => $money($change->old_price),
                    'newPrice' => $money($change->new_price),
                ]);
                ActivityLogger::log('price_change_accepted', 'Customer accepted the new price on request ' . OfferWithdrawal::reference((int) $change->quote_id), $customer, [
                    'quote_id' => (int) $change->quote_id,
                    'price_change_id' => (int) $change->id,
                ], ActivityLogger::actorFor($customer), 'projects');
            } else {
                // The customer did it themselves: no push; the company and the reopened offers are emailed.
                OfferWithdrawal::notifyDealEnded($result['cancellation'], $reopenedIds, false, CompanyOfferDecisionMail::PRICE_DECLINED, [
                    'oldPrice' => $money($change->old_price),
                    'newPrice' => $money($change->new_price),
                ]);
            }

            unset($result['change'], $result['cancellation']);

            return $result;
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'code' => 500,
                'message' => $lang === 'ar'
                    ? 'تعذّر حفظ ردك. يرجى المحاولة مرة أخرى.'
                    : 'Unable to save your answer. Please try again.',
            ];
        }
    }

    //Package Offers Start

    /**
     * The offer, only when this customer was sent it in a notification still in their inbox,
     * so ids cannot be guessed to see other companies' offers.
     */
    private function findPackageOfferForCustomer(int $offerId, int $customerId): ?PackageOffer
    {
        $received = CustomerNotification::query()
            ->where('customer_id', $customerId)
            ->whereHas('notification', fn($query) => $query
                ->where('package_offer_id', $offerId)
                ->where('status', 'published'))
            ->exists();

        return $received
            ? PackageOffer::withTrashed()->with('company')->find($offerId)
            : null;
    }

    /** @return \Illuminate\Support\Collection<int, PackageOfferResponse> keyed by package_offer_id */
    private function packageOfferResponses(int $customerId, array $offerIds): \Illuminate\Support\Collection
    {
        $offerIds = array_values(array_unique(array_filter($offerIds)));

        if (!$offerIds) {
            return collect();
        }

        return PackageOfferResponse::query()
            ->where('customer_id', $customerId)
            ->whereIn('package_offer_id', $offerIds)
            ->get()
            ->keyBy('package_offer_id');
    }

    /** active | expired | closed. A deleted offer or a company no longer on the app counts as closed. */
    private function packageOfferStatus(PackageOffer $offer): string
    {
        if ($offer->trashed() || !$this->helper->isCompanyVisible($offer->company)) {
            return 'closed';
        }

        return $offer->displayStatus();
    }

    private function formatPackageOfferResponse(?PackageOfferResponse $response): ?array
    {
        return $response ? [
            'status' => $response->status,
            'quote_id' => $response->quote_id !== null ? (int) $response->quote_id : null,
            'responded_at' => $response->responded_at?->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
        ] : null;
    }

    /** Product details already loaded in this request, by id (null: not found). */
    private array $productDetailsCache = [];

    /**
     * Details of the company products named by offer/invoice lines (product_id), keyed by id:
     * name, model, brand (the supplier), description and the company's specs (e.g. Rated Power,
     * Capacity, Warranty). Current product data; a product deleted since still shows.
     *
     * @return array<int, array>
     */
    private function itemProducts(array $items): array
    {
        $ids = collect($items)
            ->pluck('product_id')
            ->filter(fn($id) => is_numeric($id) && (int) $id > 0)
            ->map(fn($id) => (int) $id)
            ->unique();

        $missing = $ids->reject(fn(int $id) => array_key_exists($id, $this->productDetailsCache))->values();

        if ($missing->isNotEmpty()) {
            $products = Product::withTrashed()
                ->with([
                    'supplier' => fn($q) => $q->withTrashed()->select('id', 'name'),
                    'specs' => fn($q) => $q->select('id', 'product_id', 'spec_name', 'spec_value')->orderBy('id'),
                ])
                ->whereIn('id', $missing)
                ->get(['id', 'supplier_id', 'name', 'model', 'type', 'description'])
                ->keyBy('id');

            foreach ($missing as $id) {
                $product = $products->get($id);

                $this->productDetailsCache[$id] = $product ? [
                    'id' => (int) $product->id,
                    'name' => $product->name,
                    'model' => $product->model,
                    'brand' => $product->supplier?->name,
                    'type' => $product->type,
                    'description' => $product->description,
                    'specs' => $product->specs
                        ->filter(fn($spec) => filled($spec->spec_name) && filled($spec->spec_value))
                        ->map(fn($spec) => ['name' => $spec->spec_name, 'value' => $spec->spec_value])
                        ->values(),
                ] : null;
            }
        }

        return $ids->mapWithKeys(fn(int $id) => [$id => $this->productDetailsCache[$id]])->filter()->all();
    }

    /** Full offer for the details screen. */
    private function formatPackageOffer(PackageOffer $offer, ?PackageOfferResponse $response): array
    {
        $products = $this->itemProducts($offer->items ?? []);

        $company = $this->helper->isCompanyVisible($offer->company) ? $offer->company : null;
        $status = $this->packageOfferStatus($offer);

        return [
            'id' => (int) $offer->id,
            'title' => $offer->title_en,
            'ar_title' => $offer->title_ar,
            'description' => $offer->description_en,
            'ar_description' => $offer->description_ar,
            // Usually 2:1; reserve the space with width/height before it loads.
            'image' => $offer->image_path ? [
                'url' => $offer->imageUrl(),
                'width' => $offer->image_width,
                'height' => $offer->image_height,
            ] : null,
            'company' => $company ? [
                'id' => (int) $company->id,
                'name' => $company->name,
                'slug' => $company->slug,
                'city' => $company->city,
                'logo_url' => $this->helper->publicUrl($company->logo_path),
                'is_verified' => (bool) $company->is_verified,
            ] : null,
            'max_load_kw' => (float) $offer->max_load_kw,
            'items' => collect($offer->items ?? [])
                ->map(fn(array $item) => [
                    'type' => $item['type'] ?? null,
                    'product_id' => isset($item['product_id']) ? (int) $item['product_id'] : null,
                    'description' => $item['description'] ?? '',
                    'quantity' => (float) ($item['quantity'] ?? 0),
                    'unit_price' => (float) ($item['unit_price'] ?? 0),
                    'line_total' => (float) ($item['total'] ?? 0),
                    'product' => $products[(int) ($item['product_id'] ?? 0)] ?? null,
                ])
                ->values(),
            'subtotal' => (float) $offer->subtotal,
            'discount' => (float) $offer->discount,
            'price' => (float) $offer->price,
            'currency' => $offer->currency,
            'discount_percent' => $offer->discountPercent(),
            'expires_at' => $offer->expires_at?->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            'is_expired' => $offer->isExpired(),
            'status' => $status,
            // Accept / Decline buttons: only while open and not accepted yet.
            'can_respond' => $status === 'active' && $response?->status !== PackageOfferResponse::ACCEPTED,
            'my_response' => $this->formatPackageOfferResponse($response),
        ];
    }

    public function getPackageOffer(int $offerId): array
    {
        $customer = $this->helper->isCustomerAuthenticated();

        if (!$customer) {
            return ['success' => false, 'code' => 401, 'message' => 'Unauthenticated.'];
        }

        $offer = $this->findPackageOfferForCustomer($offerId, (int) $customer->id);

        if (!$offer) {
            return ['success' => false, 'code' => 404, 'message' => 'Offer not found.'];
        }

        $response = $this->packageOfferResponses((int) $customer->id, [$offer->id])->get($offer->id);

        return [
            'success' => true,
            'code' => 200,
            'message' => 'Offer retrieved successfully.',
            'data' => ['package_offer' => $this->formatPackageOffer($offer, $response)],
        ];
    }

    /**
     * The customer accepts with the devices from the load calculator. The peak load must be
     * within the offer's limit. Both sides have agreed, so this saves the request as accepted,
     * the company's offer as selected (price and items from the package, with its invoice),
     * and opens a project waiting to start, exactly as when a customer accepts an offer.
     */
    public function acceptPackageOffer(int $offerId, array $data): array
    {
        $customer = $this->helper->isCustomerAuthenticated();

        if (!$customer) {
            return ['success' => false, 'code' => 401, 'message' => 'Unauthenticated.', 'data' => null];
        }

        $customerId = (int) $customer->id;
        $offer = $this->findPackageOfferForCustomer($offerId, $customerId);

        if (!$offer) {
            return ['success' => false, 'code' => 404, 'message' => 'Offer not found.', 'data' => null];
        }

        if ($this->packageOfferStatus($offer) !== 'active') {
            return [
                'success' => false,
                'code' => 409,
                'message' => 'This offer has ended and can no longer be accepted.',
                'data' => ['reason' => 'offer_closed'],
            ];
        }

        $peakKw = isset($data['peak_load_kw'])
            ? (float) $data['peak_load_kw']
            : PackageOffer::loadToKw($data['peak_load']);
        $maxKw = (float) $offer->max_load_kw;

        if ($peakKw === null || $peakKw <= 0) {
            return [
                'success' => false,
                'code' => 422,
                'message' => 'The peak load could not be read. Send peak_load_kw as a number.',
                'data' => ['reason' => 'invalid_load'],
            ];
        }

        // Small tolerance for rounding in the app (4.999 vs 5).
        if ($peakKw > $maxKw + 0.005) {
            return [
                'success' => false,
                'code' => 422,
                'message' => "Your peak load is {$peakKw} kW. This offer covers loads up to {$maxKw} kW. Remove some devices and try again.",
                'data' => [
                    'reason' => 'load_exceeds_offer',
                    'max_load_kw' => $maxKw,
                    'peak_load_kw' => round($peakKw, 2),
                ],
            ];
        }

        try {
            $result = DB::transaction(function () use ($offer, $customer, $customerId, $data, $peakKw) {
                // One acceptance at a time per offer, so a double tap cannot open two requests.
                PackageOffer::withTrashed()->whereKey($offer->id)->lockForUpdate()->first();

                $response = PackageOfferResponse::query()
                    ->where('package_offer_id', $offer->id)
                    ->where('customer_id', $customerId)
                    ->lockForUpdate()
                    ->first();

                if ($response?->status === PackageOfferResponse::ACCEPTED) {
                    return ['already' => $response];
                }

                $lang = $this->customerApiLanguage($customerId);

                $quote = new Quote();
                $quote->customer_id = $customerId;
                $quote->company_id = $offer->company_id;
                $quote->package_offer_id = $offer->id;
                $quote->quote_name = Str::limit(trim((string) ($data['quote_name'] ?? '')) ?: $offer->title($lang), 100, '');
                $quote->estimated_load = $data['estimated_load'] ?? '';
                $quote->peak_load = filled($data['peak_load'] ?? null) ? $data['peak_load'] : round($peakKw, 2) . ' kW';
                $quote->daily_load = $data['daily_load'];
                $quote->appliances_ids = $data['appliances_ids'];
                $quote->message = $data['message'] ?? null;
                $quote->status = 'accepted';
                $quote->save();

                // The package is the company's offer, already accepted by the customer.
                $quotation = new CompanyQuotation();
                $quotation->quote_id = $quote->id;
                $quotation->customer_id = $customerId;
                $quotation->company_id = $offer->company_id;
                $quotation->price = $offer->price;
                $quotation->currency = $offer->currency;
                $quotation->message = $offer->description_en ?: $offer->title_en;
                $quotation->ar_message = $offer->description_ar ?: ($offer->title_ar ?: null);
                $quotation->commission_type = CompanyQuotation::COMMISSION_COMPANY;
                // SunXFinder commission at the company's rate now, as for a normal offer.
                $quotation->applyCommission(round((float) SolarCompany::query()->whereKey($offer->company_id)->value('commission_rate'), 2));
                $quotation->status = 'selected';
                $quotation->save();

                $this->createPackageOfferInvoice($offer, $quotation, $quote, $customer);

                [$project] = $this->createAcceptedProject(
                    $quote,
                    $quotation,
                    $customerId,
                    'The customer accepted the package offer. The project is ready for preparation.'
                );

                $response ??= new PackageOfferResponse([
                    'package_offer_id' => $offer->id,
                    'customer_id' => $customerId,
                ]);
                $response->fill([
                    'status' => PackageOfferResponse::ACCEPTED,
                    'quote_id' => $quote->id,
                    'notification_id' => $data['notification_id'] ?? $response->notification_id,
                    'responded_at' => now(),
                ])->save();

                // Email the company that its offer was accepted (queued until commit).
                SendCompanyOfferDecisionEmail::dispatch($quotation->id, CompanyOfferDecisionMail::ACCEPTED);

                return ['quote' => $quote, 'quotation' => $quotation, 'project' => $project, 'response' => $response];
            });
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'code' => 500,
                'message' => 'Unable to accept the offer. Please try again.',
                'data' => null,
            ];
        }

        if (isset($result['already'])) {
            return [
                'success' => false,
                'code' => 409,
                'message' => 'You have already accepted this offer.',
                'data' => [
                    'reason' => 'already_accepted',
                    'quote_id' => $result['already']->quote_id !== null ? (int) $result['already']->quote_id : null,
                ],
            ];
        }

        $quote = $result['quote'];

        return [
            'success' => true,
            'code' => 201,
            'message' => 'Offer accepted and project created. The company will contact you to start the installation.',
            'data' => [
                'quote_id' => (int) $quote->id,
                'offer_id' => (int) $result['quotation']->id,
                'company_id' => (int) $quote->company_id,
                'project_id' => (int) $result['project']->id,
                'offer_status' => 'selected',
                'quote_status' => 'accepted',
                'project_status' => 'accepted',
                'progress_percent' => 0,
                'quote' => [
                    'id' => (int) $quote->id,
                    'reference' => '#Q-' . str_pad((string) $quote->id, 5, '0', STR_PAD_LEFT),
                    'company_id' => (int) $quote->company_id,
                    'package_offer_id' => (int) $offer->id,
                    'quote_name' => $quote->quote_name,
                    'estimated_load' => $quote->estimated_load,
                    'peak_load' => $quote->peak_load,
                    'daily_load' => $quote->daily_load,
                    'appliances_ids' => $quote->appliances_ids,
                    'message' => $quote->message,
                    'status' => $quote->status,
                    'created_at' => $quote->created_at?->toISOString(),
                ],
                'package_offer' => $this->formatPackageOffer($offer, $result['response']),
            ],
        ];
    }

    /** The accepted offer's invoice: the package lines and discount, billed to this customer. */
    private function createPackageOfferInvoice(PackageOffer $offer, CompanyQuotation $quotation, Quote $quote, Customer $customer): Invoice
    {
        $company = $offer->company;

        return Invoice::query()->create([
            'company_quotation_id' => $quotation->id,
            'quote_id' => $quote->id,
            'company_id' => $offer->company_id,
            'customer_id' => $customer->id,
            // Unique per company: one package offer accepted once per request.
            'invoice_number' => 'PKG-' . $offer->id . '-Q' . str_pad((string) $quote->id, 5, '0', STR_PAD_LEFT),
            'invoice_date' => now()->toDateString(),
            'payment_terms' => 'Due upon acceptance',
            'payment_instructions' => null,
            'currency' => $offer->currency,
            'company_details' => [
                'name' => $company?->name,
                'email' => $company?->email,
                'phone' => $company?->phone,
                'address' => $company?->city,
            ],
            'customer_details' => [
                'name' => $customer->full_name ?: $customer->username,
                'email' => $customer->email,
                'phone' => $customer->phone,
                'address' => $customer->address,
            ],
            'items' => $offer->items ?? [],
            'subtotal' => $offer->subtotal,
            'discount' => $offer->discount,
            'tax_rate' => 0,
            'tax' => 0,
            'shipping' => 0,
            'balance_due' => $offer->price,
        ]);
    }

    /** "Not interested". Can later change to accepted while the offer is open. */
    public function declinePackageOffer(int $offerId, array $data): array
    {
        $customer = $this->helper->isCustomerAuthenticated();

        if (!$customer) {
            return ['success' => false, 'code' => 401, 'message' => 'Unauthenticated.', 'data' => null];
        }

        $customerId = (int) $customer->id;
        $offer = $this->findPackageOfferForCustomer($offerId, $customerId);

        if (!$offer) {
            return ['success' => false, 'code' => 404, 'message' => 'Offer not found.', 'data' => null];
        }

        $response = PackageOfferResponse::query()
            ->where('package_offer_id', $offer->id)
            ->where('customer_id', $customerId)
            ->first();

        if ($response?->status === PackageOfferResponse::ACCEPTED) {
            return [
                'success' => false,
                'code' => 409,
                'message' => 'You already accepted this offer, and its project has been created.',
                'data' => ['reason' => 'already_accepted', 'quote_id' => $response->quote_id !== null ? (int) $response->quote_id : null],
            ];
        }

        $response ??= new PackageOfferResponse(['package_offer_id' => $offer->id, 'customer_id' => $customerId]);
        $response->fill([
            'status' => PackageOfferResponse::DECLINED,
            'notification_id' => $data['notification_id'] ?? $response->notification_id,
            'responded_at' => now(),
        ])->save();

        return [
            'success' => true,
            'code' => 200,
            'message' => 'Offer declined.',
            'data' => ['package_offer' => $this->formatPackageOffer($offer, $response)],
        ];
    }

    //Package Offers End

    //Ratings Start

    /**
     * Customer rates the company whose offer they accepted on a quote.
     * One rating per quote; overall stars 1-5 plus optional 1-4 answers per question.
     */
    public function submitRating(array $data): array
    {
        try {
            $customer = $this->helper->isCustomerAuthenticated();

            if (!$customer) {
                return [
                    'success' => false,
                    'code' => 401,
                    'message' => 'Unauthenticated.',
                    'data' => null,
                ];
            }

            $quote = Quote::query()->with('project:id,quote_id')->find($data['quote_id']);

            if (!$quote) {
                return [
                    'success' => false,
                    'code' => 404,
                    'message' => 'Quote request not found.',
                    'data' => null,
                ];
            }

            // Someone else's quote is "not found", like every other customer route.
            if ((int) $quote->customer_id !== (int) $customer->id) {
                return [
                    'success' => false,
                    'code' => 404,
                    'message' => 'Quote request not found.',
                    'data' => null,
                ];
            }

            // Only the company whose offer was accepted can be rated.
            $acceptedOffer = CompanyQuotation::query()
                ->where('quote_id', $quote->id)
                ->where('status', 'selected')
                ->first();

            if (!$acceptedOffer) {
                return [
                    'success' => false,
                    'code' => 422,
                    'message' => 'You can rate a company after accepting its offer.',
                    'data' => ['reason' => 'no_accepted_offer'],
                ];
            }

            if ((int) $acceptedOffer->company_id !== (int) $data['company_id']) {
                return [
                    'success' => false,
                    'code' => 422,
                    'message' => 'You can only rate the company whose offer you accepted.',
                    'data' => ['reason' => 'company_mismatch'],
                ];
            }

            if ($notConfirmed = $this->handoverNotConfirmedResponse($quote)) {
                return $notConfirmed;
            }

            $alreadyRated = Rating::query()
                ->where('customer_id', $customer->id)
                ->where('quote_id', $quote->id)
                ->exists();

            if ($alreadyRated) {
                return $this->alreadyRatedResponse();
            }

            // Answers: only active questions, each once, value on the 1-4 scale.
            $activeQuestionIds = RatingQuestion::query()->active()->pluck('id')->map(fn($id) => (int) $id)->all();

            $answers = collect($data['answers'] ?? [])
                ->filter(fn($answer) => in_array((int) $answer['question_id'], $activeQuestionIds, true))
                ->keyBy(fn($answer) => (int) $answer['question_id'])
                ->map(fn($answer) => (int) $answer['value']);

            $comment = trim((string) ($data['comment'] ?? ''));

            $rating = DB::transaction(function () use ($customer, $quote, $acceptedOffer, $data, $answers, $comment) {
                $rating = Rating::query()->create([
                    'customer_id' => $customer->id,
                    'company_id' => $acceptedOffer->company_id,
                    'quote_id' => $quote->id,
                    // Taken from the server, not the request, so they always match the quote.
                    'offer_id' => $acceptedOffer->id,
                    'project_id' => $quote->project?->id,
                    'stars' => (int) $data['stars'],
                    'comment' => $comment !== '' ? $comment : null,
                    'is_visible' => true,
                ]);

                foreach ($answers as $questionId => $value) {
                    $rating->answers()->create([
                        'question_id' => $questionId,
                        'value' => $value,
                    ]);
                }

                return $rating;
            });

            $summary = $this->companyRatingSummaries([(int) $rating->company_id])[(int) $rating->company_id]
                ?? ['rating' => null, 'reviews' => 0];

            return [
                'success' => true,
                'code' => 201,
                'message' => 'Thank you for your rating',
                'data' => [
                    'ratingDetails' => [
                        'id' => (int) $rating->id,
                        'quote_id' => (int) $rating->quote_id,
                        'company_id' => (int) $rating->company_id,
                        'offer_id' => (int) $rating->offer_id,
                        'project_id' => $rating->project_id ? (int) $rating->project_id : null,
                        'stars' => (int) $rating->stars,
                        'comment' => $rating->comment,
                        'answers' => $answers->map(fn($value, $questionId) => [
                            'question_id' => (int) $questionId,
                            'value' => $value,
                        ])->values()->all(),
                        'created_at' => $rating->created_at?->toISOString(),
                        'company_rating' => $summary['rating'],
                        'company_reviews' => $summary['reviews'],
                    ],
                ],
            ];
        } catch (UniqueConstraintViolationException $e) {
            // Two taps at once: the unique index stops the second row.
            return $this->alreadyRatedResponse();
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'code' => 500,
                'message' => 'Unable to submit your rating. Please try again.',
                'data' => null,
            ];
        }
    }

    public function updateRating(int $ratingId, array $data): array
    {
        $lang = 'en';

        try {
            $customer = $this->helper->isCustomerAuthenticated();

            if (!$customer) {
                return [
                    'success' => false,
                    'code' => 401,
                ] + $this->helper->ratingResponseMessages('unauthenticated', $lang) + [
                    'data' => null,
                ];
            }

            $lang = $this->customerApiLanguage((int) $customer->id);

            // Scope by the token owner so a caller cannot confirm another customer's rating exists.
            $rating = Rating::query()
                ->where('customer_id', $customer->id)
                ->find($ratingId);

            if (!$rating) {
                return [
                    'success' => false,
                    'code' => 404,
                ] + $this->helper->ratingResponseMessages('not_found', $lang) + [
                    'data' => null,
                ];
            }

            $rating->stars = (int) $data['stars'];
            if (array_key_exists('comment', $data)) {
                // ConvertEmptyStringsToNull turns an explicitly cleared comment into null.
                $rating->comment = $data['comment'];
            }
            $rating->save();

            $summary = $this->companyRatingSummaries([(int) $rating->company_id])[(int) $rating->company_id]
                ?? ['rating' => null, 'reviews' => 0];

            return [
                'success' => true,
                'code' => 200,
            ] + $this->helper->ratingResponseMessages('update_success', $lang) + [
                'data' => [
                    'ratingDetails' => [
                        'id' => (int) $rating->id,
                        'quote_id' => (int) $rating->quote_id,
                        'company_id' => (int) $rating->company_id,
                        'stars' => (int) $rating->stars,
                        'rating' => (int) $rating->stars,
                        'comment' => $rating->comment,
                        'is_mine' => true,
                        'company_rating' => $summary['rating'],
                        'company_reviews' => $summary['reviews'],
                    ],
                ],
            ];
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'code' => 500,
            ] + $this->helper->ratingResponseMessages('update_failed', $lang) + [
                'data' => null,
            ];
        }
    }

    public function deleteRating(int $ratingId): array
    {
        $lang = 'en';

        try {
            $customer = $this->helper->isCustomerAuthenticated();

            if (!$customer) {
                return [
                    'success' => false,
                    'code' => 401,
                ] + $this->helper->ratingResponseMessages('unauthenticated', $lang) + [
                    'data' => null,
                ];
            }

            $lang = $this->customerApiLanguage((int) $customer->id);

            // Ownership is checked on the server for every delete request.
            $rating = Rating::query()
                ->where('customer_id', $customer->id)
                ->find($ratingId);

            if (!$rating) {
                return [
                    'success' => false,
                    'code' => 404,
                ] + $this->helper->ratingResponseMessages('not_found', $lang) + [
                    'data' => null,
                ];
            }

            $companyId = (int) $rating->company_id;

            DB::transaction(function () use ($rating, $customer) {
                foreach ($rating->answers()->get() as $answer) {
                    $this->helper->archiveItem($answer, 'rating_answer', (int) $customer->id, 'app');
                    $answer->delete();
                }

                $this->helper->archiveItem($rating, 'rating', (int) $customer->id, 'app');
                $rating->delete();
            });

            $summary = $this->companyRatingSummaries([$companyId])[$companyId]
                ?? ['rating' => null, 'reviews' => 0];

            return [
                'success' => true,
                'code' => 200,
            ] + $this->helper->ratingResponseMessages('delete_success', $lang) + [
                'data' => [
                    'company_rating' => $summary['rating'],
                    'company_reviews' => $summary['reviews'],
                ],
            ];
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'code' => 500,
            ] + $this->helper->ratingResponseMessages('delete_failed', $lang) + [
                'data' => null,
            ];
        }
    }

    private function customerApiLanguage(int $customerId): string
    {
        $lang = CustomerDeviceToken::query()
            ->where('customer_id', $customerId)
            ->orderByDesc('last_used_at')
            ->value('lang');

        return strtolower((string) $lang) === 'ar' ? 'ar' : 'en';
    }

    /** Active questions and the 1-4 answer labels, for the app's rating screen. */
    public function getRatingForm(?int $quoteId = null): array
    {
        try {
            // With a quote_id, refuse until that handover is confirmed (someone else's quote: 404).
            if ($quoteId) {
                $customer = $this->helper->isCustomerAuthenticated();
                $quote = $customer
                    ? Quote::query()->where('customer_id', $customer->id)->find($quoteId)
                    : null;

                if (!$quote) {
                    return ['success' => false, 'code' => 404, 'message' => 'Quote request not found.', 'data' => null];
                }

                if ($notConfirmed = $this->handoverNotConfirmedResponse($quote)) {
                    return $notConfirmed;
                }
            }

            /** @var \Illuminate\Database\Eloquent\Collection<int, RatingQuestion> $questionRows */
            $questionRows = RatingQuestion::query()
                ->active()
                ->ordered()
                ->get(['id', 'title_en', 'title_ar', 'question_en', 'question_ar']);

            $questions = $questionRows
                ->map(fn(RatingQuestion $question) => [
                    'id' => (int) $question->id,
                    'title_en' => $question->title_en,
                    'title_ar' => $question->title_ar,
                    'question_en' => $question->question_en,
                    'question_ar' => $question->question_ar,
                ])
                ->values()
                ->all();

            /** @var \Illuminate\Database\Eloquent\Collection<int, RatingValue> $valueRows */
            $valueRows = RatingValue::query()
                ->orderBy('value')
                ->get(['value', 'label_en', 'label_ar']);

            $values = $valueRows
                ->map(fn(RatingValue $value) => [
                    'value' => (int) $value->value,
                    'label_en' => $value->label_en,
                    'label_ar' => $value->label_ar,
                ])
                ->values()
                ->all();

            return [
                'success' => true,
                'code' => 200,
                'message' => 'Rating form retrieved successfully.',
                'data' => [
                    'questions' => $questions,
                    'values' => $values,
                    'stars' => ['min' => Rating::MIN_STARS, 'max' => Rating::MAX_STARS],
                ],
            ];
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'code' => 500,
                'message' => 'Unable to load the rating form.',
                'data' => null,
            ];
        }
    }

    /**
     * Average stars and count of visible ratings, keyed by company ID.
     * Companies without ratings are left out.
     *
     * @return array<int, array{rating: float, reviews: int}>
     */
    public function companyRatingSummaries(array $companyIds): array
    {
        if (empty($companyIds)) {
            return [];
        }

        return Rating::query()
            ->visible()
            ->whereIn('company_id', $companyIds)
            ->groupBy('company_id')
            ->selectRaw('company_id, AVG(stars) as avg_stars, COUNT(*) as total')
            ->get()
            ->mapWithKeys(fn($row) => [
                (int) $row->company_id => [
                    'rating' => round((float) $row->avg_stars, 1),
                    'reviews' => (int) $row->total,
                ],
            ])
            ->all();
    }

    /**
     * Rating is open only after the customer confirmed the handover (project completed).
     * Returns the 422 response, or null when rating is allowed.
     */
    private function handoverNotConfirmedResponse(Quote $quote): ?array
    {
        $projectStatus = Project::query()->where('quote_id', $quote->id)->value('status');

        if ($projectStatus === Project::COMPLETED || $quote->status === 'completed') {
            return null;
        }

        $ar = $this->customerPreferredLanguage((int) $quote->customer_id) === 'ar';

        return [
            'success' => false,
            'code' => 422,
            'message' => $ar
                ? 'يمكنك تقييم الشركة بعد تأكيد استلام المنظومة.'
                : 'You can rate the company after you confirm the handover.',
            'data' => ['reason' => 'handover_not_confirmed'],
        ];
    }

    private function alreadyRatedResponse(): array
    {
        return [
            'success' => false,
            'code' => 422,
            'message' => 'You have already rated this company for this request',
            'data' => ['reason' => 'already_rated'],
        ];
    }

    //Ratings End

    public function getProjectProgress(int $projectId): Project|array|null
    {
        $customer = $this->helper->isCustomerAuthenticated();

        if (!$customer) {
            return [
                'success' => false,
                'code' => 401,
                'message' => 'Unauthenticated.',

            ];
        }

        $customerId = data_get($customer, 'id');

        if (!$customerId) {
            return [
                'success' => false,
                'code' => 401,
                'message' => 'Unable to identify the authenticated customer.',
            ];
        }

        $project = Project::query()
            ->whereKey($projectId)
            ->where('customer_id', $customerId)
            ->with([
                'quote',
                'customer',
                'companyQuotation',
                'milestones' => function ($query) {
                    $query->orderBy('sort_order')
                        ->orderBy('id');
                },
                'updates' => function ($query) {
                    $query->where('visible_to_customer', true)
                        ->orderByDesc('created_at');
                },
                'pendingPriceChange.company:id,name',
            ])
            ->first();

        if ($project) {
            // Same shape as "price_change" in My Quotes; null when nothing is waiting.
            $change = $project->pendingPriceChange;
            $project->unsetRelation('pendingPriceChange');
            $project->setAttribute('price_change', $change?->toApi());
        }

        return $project;
    }

    public function saveCustomerDeviceToken(
        int $customerId,
        string $token,
        string $platform,
        string $lang = 'en',
        ?string $deviceName = null,
        ?bool $isActive = null
    ): CustomerDeviceToken {
        $lang = strtolower($lang) === 'ar' ? 'ar' : 'en';

        $tokenHash = hash('sha256', $token);

        $values = [
            'customer_id' => $customerId,
            'fcm_token' => $token,
            'platform' => $platform,
            'lang' => $lang,
            'device_name' => $deviceName,
            'last_used_at' => now(),
        ];

        // Only change the toggle when the client sends it, so a plain
        // token refresh doesn't re-enable notifications the user turned off.
        if ($isActive !== null) {
            $values['is_active'] = $isActive;
        }

        return CustomerDeviceToken::updateOrCreate(
            ['token_hash' => $tokenHash],
            $values
        );
    }

    public function getCustomerNotifications(array $filters = []): array
    {
        // Resolve the authenticated customer in the repository.
        $customer = $this->helper->isCustomerAuthenticated();

        if (!$customer) {
            return [
                'success' => false,
                'code' => 401,
                'message' => 'Unauthenticated.',

            ];
        }

        $customerId = $customer->id;

        $query = CustomerNotification::query()
            ->with(['notification.company', 'notification.packageOffer.company'])
            ->where('customer_id', $customerId)
            ->whereHas('notification', function ($query) {
                $query->where('status', 'published');
            });

        $unreadCount = (clone $query)
            ->whereNull('read_at')
            ->count();

        $perPage = min(
            max((int) ($filters['per_page'] ?? 20), 1),
            100
        );

        // id breaks ties: two notifications in the same second keep the newest first.
        $recipients = $query
            ->latest('created_at')
            ->latest('id')
            ->paginate($perPage);

        /** @var \Illuminate\Support\Collection<int, CustomerNotification> $recipientRows */
        $recipientRows = $recipients->getCollection();

        $offerResponses = $this->packageOfferResponses(
            (int) $customerId,
            $recipientRows->pluck('notification.package_offer_id')->all()
        );

        $notifications = $recipientRows
            ->map(fn(CustomerNotification $recipient) => $this->formatCustomerNotification($recipient, $offerResponses))
            ->filter()
            ->values();

        return [
            'unread_count' => $unreadCount,
            'notifications' => $notifications->all(),
            'pagination' => [
                'current_page' => $recipients->currentPage(),
                'last_page' => $recipients->lastPage(),
                'per_page' => $recipients->perPage(),
                'total' => $recipients->total(),
            ],
        ];
    }

    public function markNotificationAsRead($notificationId): array
    {

        $customer = $this->helper->isCustomerAuthenticated();

        if (!$customer) {
            return [
                'success' => false,
                'code' => 401,
                'message' => 'Unauthenticated.',

            ];
        }


        $customerID = $customer->id;

        // The list returns the notification id (tbl_notifications.id) as "id", so look it up
        // by notification_id; previously this matched the recipient row id by mistake.
        $notification = CustomerNotification::query()
            ->where('notification_id', (int) $notificationId)
            ->where('customer_id', $customerID)
            ->first();

        if (!$notification) {
            return [
                'success' => false,
                'code' => 404,
                'message' => 'Notification not found',
            ];
        }

        // Mark as read
        if (is_null($notification->read_at)) {
            $notification->update([
                'read_at' => now(),
            ]);
        }

        // Get remaining unread count
        $unreadCount = CustomerNotification::query()->where('customer_id', $customerID)->whereNull('read_at')->count();

        return [
            'success' => true,
            'code' => 200,
            'message' => 'Notification marked as read successfully',
            'notificationDetails' => [
                'id' => (int) $notification->notification_id,
                'is_read' => true,
                'read_at' => $notification->fresh()->read_at?->toISOString(),
            ],
            'unread_count' => $unreadCount,
        ];
    }

    /** One inbox item with its full campaign content (image, company, offer, button). */
    public function getCustomerNotification(int $notificationId): array
    {
        $customer = $this->helper->isCustomerAuthenticated();

        if (!$customer) {
            return ['success' => false, 'code' => 401, 'message' => 'Unauthenticated.'];
        }

        $recipient = CustomerNotification::query()
            ->with(['notification.company', 'notification.packageOffer.company'])
            ->where('notification_id', $notificationId)
            ->where('customer_id', $customer->id)
            ->whereHas('notification', fn($query) => $query->where('status', 'published'))
            ->first();

        $offerResponses = $recipient
            ? $this->packageOfferResponses((int) $customer->id, [$recipient->notification?->package_offer_id])
            : collect();
        $data = $recipient ? $this->formatCustomerNotification($recipient, $offerResponses) : null;

        if (!$data) {
            return ['success' => false, 'code' => 404, 'message' => 'Notification not found'];
        }

        return ['success' => true, 'code' => 200, 'notification' => $data];
    }

    /**
     * App shape of an inbox item. "body"/"ar_body" are always plain text (safe for any
     * app version); rich campaigns add "body_html"/"ar_body_html" (sanitized HTML).
     */
    private function formatCustomerNotification(CustomerNotification $recipient, ?\Illuminate\Support\Collection $offerResponses = null): ?array
    {
        $notification = $recipient->notification;

        if (!$notification) {
            return null;
        }

        $isHtml = $notification->format === 'html';
        $plain = fn(?string $text) => $text === null ? null : ($isHtml ? $this->helper->plainText($text) : $text);
        $iso = fn($date) => $date ? $date->copy()->utc()->format('Y-m-d\TH:i:s\Z') : null;

        // A company hidden since the campaign was sent loses its card and "View company" link.
        $company = $this->helper->isCompanyVisible($notification->company) ? $notification->company : null;
        $hasOffer = $notification->offer_title_en !== null;
        $currency = $notification->offer_currency ?: 'SDG';

        // A package offer the customer can accept or decline (GET /package-offers/{id}).
        $packageOffer = $notification->package_offer_id ? $notification->packageOffer : null;
        $packageOfferResponse = $packageOffer ? $offerResponses?->get($packageOffer->id) : null;
        $packageOfferStatus = $packageOffer ? $this->packageOfferStatus($packageOffer) : null;

        $action = null;
        if ($packageOffer && !$notification->link_url) {
            $action = [
                'type' => 'package_offer',
                'url' => 'sunxfinder://package-offer/' . $packageOffer->id,
                'label' => 'View offer',
                'ar_label' => 'تفاصيل العرض',
            ];
        } elseif ($notification->link_url) {
            $action = [
                'type' => Str::startsWith(strtolower($notification->link_url), 'sunxfinder://') ? 'deep_link' : 'url',
                'url' => $notification->link_url,
                'label' => $notification->link_label_en ?: 'View',
                'ar_label' => $notification->link_label_ar ?: 'عرض',
            ];
        } elseif ($company) {
            $action = [
                'type' => 'company',
                'url' => 'sunxfinder://company/' . $company->slug,
                'label' => 'View company',
                'ar_label' => 'عرض الشركة',
            ];
        }

        return [
            'id' => $notification->id,
            'type' => $notification->type,
            'is_sponsored' => (bool) $notification->is_sponsored,
            // The customer's request this is about: the same id as in /my-quotes.
            'quote_id' => $notification->quote_id !== null ? (int) $notification->quote_id : null,
            'title' => $notification->title_en,
            'ar_title' => $notification->title_ar,
            'body' => $plain($notification->message_en),
            'ar_body' => $plain($notification->message_ar),
            'format' => $isHtml ? 'html' : 'text',
            'body_html' => $isHtml ? $notification->message_en : null,
            'ar_body_html' => $isHtml ? $notification->message_ar : null,
            'image' => $notification->image_path ? [
                'url' => $notification->imageUrl(),
                'width' => $notification->image_width,
                'height' => $notification->image_height,
            ] : null,
            'company' => $company ? [
                'id' => (int) $company->id,
                'name' => $company->name,
                'slug' => $company->slug,
                'city' => $company->city,
                'logo_url' => $this->helper->publicUrl($company->logo_path),
                'is_verified' => (bool) $company->is_verified,
            ] : null,
            'offer' => $hasOffer ? [
                'title' => $notification->offer_title_en,
                'ar_title' => $notification->offer_title_ar,
                'price' => $notification->offer_price !== null ? (float) $notification->offer_price : null,
                'old_price' => $notification->offer_old_price !== null ? (float) $notification->offer_old_price : null,
                'currency' => $currency,
                'discount_percent' => $notification->offerDiscountPercent(),
                'expires_at' => $iso($notification->offer_expires_at),
                'is_expired' => $notification->offer_expires_at?->isPast() ?? false,
            ] : null,
            'package_offer' => $packageOffer ? [
                'id' => (int) $packageOffer->id,
                'max_load_kw' => (float) $packageOffer->max_load_kw,
                'status' => $packageOfferStatus,
                'can_respond' => $packageOfferStatus === 'active'
                    && $packageOfferResponse?->status !== PackageOfferResponse::ACCEPTED,
                'my_response' => $this->formatPackageOfferResponse($packageOfferResponse),
            ] : null,
            'action' => $action,
            'read' => $recipient->read_at !== null,
            'read_at' => $iso($recipient->read_at),
            'created_at' => $iso($recipient->created_at),
        ];
    }

    public function markAllNotificationsAsRead(): array
    {

        $customer = $this->helper->isCustomerAuthenticated();

        if (!$customer) {
            return [
                'success' => false,
                'code' => 401,
                'message' => 'Unauthenticated.',

            ];
        }

        $customerID = $customer->id;

        // Mark all unread notifications as read
        $updatedCount = CustomerNotification::query()->where('customer_id', $customerID)->whereNull('read_at')
            ->update([
                'read_at' => now(),
            ]);

        return [
            'success' => true,
            'code' => 200,
            'message' => 'All notifications marked as read successfully',
            'notificationDetails' => [
                'updated_count' => $updatedCount,
                'unread_count' => 0,
            ],
        ];
    }

    public function deleteAccount(): array
    {
        $lang = 'en';

        try {
            $customer = $this->helper->isCustomerAuthenticated();

            if (!$customer) {
                return [
                    'success' => false,
                    'code' => 401,
                    'message' => 'Unauthenticated.',
                ];
            }

            $lang = $this->customerPreferredLanguage($customer->id);

            $hasUnfinishedProject = Project::query()
                ->where('customer_id', $customer->id)
                ->where(function ($query) {
                    $query->whereNull('status')
                        ->orWhere('status', '!=', 'completed')
                        ->orWhereHas('milestones', function ($milestoneQuery) {
                            $milestoneQuery
                                ->whereNull('status')
                                ->orWhere('status', '!=', 'completed');
                        });
                })
                ->exists();

            if ($hasUnfinishedProject) {
                return [
                    'success' => false,
                    'code' => 409,
                    'message' => $lang === 'ar'
                        ? 'لا يمكن حذف حسابك لوجود مشروع نشط. يُرجى الانتظار حتى اكتمال المشروع.'
                        : 'Your account cannot be deleted while you have an active project. Please wait until the project is completed.',
                ];
            }

            // Soft deletes the account with all its quotes, offers, projects,
            // notifications and ratings, and signs out every device.
            $counts = $this->helper->softDeleteCustomerData($customer, 'app');

            ActivityLogger::log('account_deleted', 'Customer deleted their own account from the app', $customer, $counts, ActivityLogger::actorFor($customer), 'customers');

            return [
                'success' => true,
                'code' => 200,
                'message' => $lang === 'ar'
                    ? 'تم حذف حسابك بنجاح.'
                    : 'Your account has been deleted successfully.',
            ];
        } catch (Throwable $e) {
            report($e);

            return [
                'success' => false,
                'code' => 500,
                'message' => $lang === 'ar'
                    ? 'تعذر حذف حسابك. يرجى المحاولة مرة أخرى.'
                    : 'Unable to delete your account. Please try again.',
            ];
        }
    }

    private function customerPreferredLanguage(int $customerId): string
    {
        return strtolower((string) CustomerDeviceToken::query()
            ->where('customer_id', $customerId)
            ->orderByDesc('last_used_at')
            ->value('lang')) === 'ar' ? 'ar' : 'en';
    }

    public function logout(): array
    {
        $customer = auth('sanctum')->user();

        if (!$customer) {
            return [
                'success' => false,
                'code' => 401,
                'message' => 'Unauthenticated.',
            ];
        }

        $token = $customer->currentAccessToken();

        if ($token) {
            $token->delete();
        }

        ActivityLogger::log('logout', 'Signed out of the mobile app', $customer, [], ActivityLogger::actorFor($customer), 'auth');

        return [
            'success' => true,
            'code' => 200,
            'message' => 'Logged out successfully.',
        ];
    }

    //Password Reset (public, no token) Start

    /**
     * Step 1: phone + email must belong to the same active customer; send a 6-digit code.
     */
    public function forgotPassword(array $data): array
    {
        $lang = $data['lang'];
        $channel = $data['channel'];

        if (!in_array($channel, OtpRepository::availableChannels(), true)) {
            return $this->passwordResetError(422, 'channel_unavailable', $lang, [
                'available_channels' => OtpRepository::availableChannels(),
            ]);
        }

        // No email typed: tell the customer why they cannot reset by email.
        if (trim((string) ($data['email'] ?? '')) === '') {
            return $this->passwordResetWithoutEmail($data['phone'], $lang);
        }

        $found = $this->findCustomerForPasswordReset($data['phone'], $data['email'], $lang);

        if (!$found['success']) {
            return $found;
        }

        $customer = $found['customer'];

        $sent = $this->otpRepository->sendPasswordResetCode(
            'customer',
            strtolower($customer->email),
            (string) ($customer->full_name ?: $customer->username),
            'customer',
            $lang,
            $channel,
            $customer->phone
        );

        if (!$sent['success']) {
            return $this->passwordResetError(503, $sent['reason'], $lang);
        }

        return [
            'success' => true,
            'code' => 200,
            'message' => $this->passwordResetMessage($channel === 'sms' ? 'code_sent_sms' : 'code_sent_email', $lang),
            'data' => [
                'channel' => $channel,
                'sent_to' => $channel === 'sms'
                    ? $this->maskPhone($customer->phone)
                    : $this->maskEmail($customer->email),
                'otp_length' => 6,
                'expires_in' => OtpRepository::EXPIRES_SECONDS,
                'available_channels' => OtpRepository::availableChannels(),
            ],
        ];
    }

    /**
     * Step 2: check the code; a correct code is exchanged for a reset token.
     */
    public function verifyPasswordResetOtp(array $data): array
    {
        $lang = $data['lang'];

        $found = $this->findCustomerForPasswordReset($data['phone'], $data['email'], $lang);

        if (!$found['success']) {
            return $found;
        }

        $email = strtolower($found['customer']->email);

        $check = $this->otpRepository->verifyPasswordResetCode('customer', $email, $data['otp']);

        if (!$check['success']) {
            return $this->passwordResetError(422, $check['reason'], $lang, array_filter([
                'attempts_remaining' => $check['attempts_remaining'] ?? null,
            ], fn($value) => $value !== null));
        }

        $this->otpRepository->consume($check['otp']);

        $token = $this->otpRepository->issueResetToken('customer', $email);

        return [
            'success' => true,
            'code' => 200,
            'message' => $this->passwordResetMessage('code_verified', $lang),
            'data' => [
                'reset_token' => $token['token'],
                'expires_in' => OtpRepository::RESET_TOKEN_EXPIRES_SECONDS,
            ],
        ];
    }

    /**
     * Step 3: set the new password with the reset token. Signs the customer out everywhere.
     */
    public function resetPassword(array $data): array
    {
        $lang = $data['lang'];

        $found = $this->findCustomerForPasswordReset($data['phone'], $data['email'], $lang);

        if (!$found['success']) {
            return $found;
        }

        $customer = $found['customer'];
        $email = strtolower($customer->email);

        $check = $this->otpRepository->verifyResetToken('customer', $email, $data['reset_token']);

        if (!$check['success']) {
            return $this->passwordResetError(422, $check['reason'], $lang);
        }

        // The "hashed" cast hashes the new password.
        $customer->password = $data['password'];
        $customer->save();

        // Revoking the Sanctum tokens signs the app out on every device; it must log in again.
        $customer->tokens()->delete();

        $this->otpRepository->consume($check['otp']);

        return [
            'success' => true,
            'code' => 200,
            'message' => $this->passwordResetMessage('password_reset', $lang),
        ];
    }

    private function findCustomerForPasswordReset(string $phone, string $email, string $lang): array
    {
        $customer = Customer::query()
            ->whereRaw('LOWER(email) = ?', [strtolower(trim($email))])
            ->first();

        // Phones are stored as 0XXXXXXXXX or +249XXXXXXXXX: compare the last 9 digits.
        $lastDigits = fn(?string $value) => substr(preg_replace('/\D/', '', (string) $value), -9);

        if (!$customer || $lastDigits($customer->phone) === '' || $lastDigits($customer->phone) !== $lastDigits($phone)) {
            return $this->passwordResetError(404, 'account_not_found', $lang);
        }

        if ($customer->status !== 'active' || !$customer->is_active) {
            return $this->passwordResetError(403, 'account_inactive', $lang);
        }

        return ['success' => true, 'customer' => $customer];
    }

    /**
     * Forgot password with the phone only. Codes are sent by email, so: an account with no
     * email gets "no_email" (contact support); one that has an email must type it.
     */
    private function passwordResetWithoutEmail(string $phone, string $lang): array
    {
        $lastDigits = substr(preg_replace('/\D/', '', $phone), -9);

        $customer = strlen($lastDigits) === 9
            ? Customer::query()->where('phone', 'like', '%' . $lastDigits)->first()
            : null;

        if (!$customer) {
            return $this->passwordResetError(404, 'account_not_found', $lang);
        }

        if ($customer->status !== 'active' || !$customer->is_active) {
            return $this->passwordResetError(403, 'account_inactive', $lang);
        }

        return empty($customer->email)
            ? $this->passwordResetError(422, 'no_email', $lang)
            : $this->passwordResetError(422, 'email_required', $lang);
    }

    private function passwordResetError(int $code, string $reason, string $lang, array $extra = []): array
    {
        return [
            'success' => false,
            'code' => $code,
            'reason' => $reason,
            'message' => $this->passwordResetMessage($reason, $lang),
            'extra' => $extra,
        ];
    }

    private function passwordResetMessage(string $key, string $lang): string
    {
        $messages = [
            'code_sent_email' => [
                'en' => 'We sent a 6-digit code to your email. It expires in 5 minutes.',
                'ar' => 'أرسلنا رمزاً من 6 أرقام إلى بريدك الإلكتروني. تنتهي صلاحيته خلال خمس دقائق.',
            ],
            'code_sent_sms' => [
                'en' => 'We sent a 6-digit code to your phone. It expires in 5 minutes.',
                'ar' => 'أرسلنا رمزاً من 6 أرقام إلى هاتفك. تنتهي صلاحيته خلال خمس دقائق.',
            ],
            'code_verified' => [
                'en' => 'Code verified. You can now set a new password.',
                'ar' => 'تم التحقق من الرمز. يمكنك الآن تعيين كلمة مرور جديدة.',
            ],
            'password_reset' => [
                'en' => 'Your password has been reset. Please log in with your new password.',
                'ar' => 'تمت إعادة تعيين كلمة المرور. يرجى تسجيل الدخول بكلمة المرور الجديدة.',
            ],
            'account_not_found' => [
                'en' => 'No account matches this phone number and email.',
                'ar' => 'لا يوجد حساب مطابق لرقم الهاتف والبريد الإلكتروني.',
            ],
            'account_inactive' => [
                'en' => 'This account is inactive. Please contact support.',
                'ar' => 'هذا الحساب غير نشط. يرجى التواصل مع الدعم.',
            ],
            'no_email' => [
                'en' => 'No email on this account, so we cannot send a reset code. Please contact support.',
                'ar' => 'لا يوجد بريد إلكتروني في هذا الحساب، لذا لا يمكننا إرسال رمز إعادة التعيين. يرجى التواصل مع الدعم.',
            ],
            'email_required' => [
                'en' => 'Please enter the email address on your account.',
                'ar' => 'يرجى إدخال البريد الإلكتروني المسجّل في حسابك.',
            ],
            'channel_unavailable' => [
                'en' => 'SMS is not available yet. Please use email.',
                'ar' => 'الرسائل النصية غير متاحة حالياً. يرجى استخدام البريد الإلكتروني.',
            ],
            'send_failed' => [
                'en' => 'We could not send the code right now. Please try again in a moment.',
                'ar' => 'تعذّر إرسال الرمز حالياً. يرجى المحاولة بعد قليل.',
            ],
            'no_active_code' => [
                'en' => 'No active code was found. Please request a new code.',
                'ar' => 'لا يوجد رمز صالح. يرجى طلب رمز جديد.',
            ],
            'expired' => [
                'en' => 'This code has expired. Please request a new code.',
                'ar' => 'انتهت صلاحية الرمز. يرجى طلب رمز جديد.',
            ],
            'too_many_attempts' => [
                'en' => 'Too many incorrect attempts. Please request a new code.',
                'ar' => 'محاولات خاطئة كثيرة. يرجى طلب رمز جديد.',
            ],
            'incorrect_code' => [
                'en' => 'The code is incorrect.',
                'ar' => 'الرمز غير صحيح.',
            ],
            'invalid_reset_token' => [
                'en' => 'Your reset session has expired. Please request a new code.',
                'ar' => 'انتهت جلسة إعادة التعيين. يرجى طلب رمز جديد.',
            ],
        ];

        return $messages[$key][$lang] ?? $messages[$key]['en'] ?? $key;
    }

    private function maskEmail(string $email): string
    {
        [$name, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($name, 0, 2) . str_repeat('*', max(3, mb_strlen($name) - 2)) . '@' . $domain;
    }

    private function maskPhone(?string $phone): string
    {
        $phone = (string) $phone;

        return substr($phone, 0, 3) . str_repeat('*', max(0, strlen($phone) - 5)) . substr($phone, -2);
    }

    //Password Reset End

}
