<?php

namespace App\Helpers;

use App\Models\SolarCompany;
use App\Models\ArchivedItem;
use Illuminate\Support\Str;
use App\Models\Product;
use App\Models\ProductSpec;
use App\Models\CompanyQuotation;
use App\Models\CustomerDeviceToken;
use App\Models\CustomerNotification;
use App\Models\Invoice;
use App\Models\Project;
use App\Models\ProjectMilestone;
use App\Models\ProjectUpdate;
use App\Models\Quote;
use App\Models\Rating;
use App\Models\RatingAnswer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use App\Repositories\Admin\AdminRepository;
use App\Repositories\Company\CompanyRepository;
use Kreait\Firebase\Messaging\CloudMessage;
use Throwable;


class Helper
{

    public function isCustomerAuthenticated(): ?\App\Models\Customer
    {
        $customer = auth('sanctum')->user();

        return $customer instanceof \App\Models\Customer
            ? $customer
            : null;
    }

    public function transformCompany(
        SolarCompany $company,
        bool $detailed = false
    ): array {
        // Lists preload these with withAvg/withCount; otherwise query them here.
        $attributes = $company->getAttributes();

        $ratingSummary = array_key_exists('visible_rating', $attributes)
            ? [
                'rating' => $company->visible_rating !== null ? round((float) $company->visible_rating, 1) : null,
                'reviews' => (int) ($company->visible_reviews ?? 0),
            ]
            : $company->ratingSummary();

        $data = [
            'id' => (int) $company->id,
            'name' => $company->name,
            'slug' => $company->slug,
            'city' => $company->city,
            'logo_url' => $this->publicUrl($company->logo_path),
            'cover_image_url' => null,
            // Null until the company has at least one visible rating.
            'rating' => $ratingSummary['rating'],
            'reviews_count' => $ratingSummary['reviews'],
            'services' => $this->splitList($company->services),
            'ar_services' => $this->splitList($company->ar_services),
            'is_verified' => (bool) $company->is_verified,
            'year_of_exp' => $company->year_of_exp,
            'number_of_projects' => $company->number_of_projects,
            'status' => $company->status,
            'on_app' => (bool) $company->on_app,
            // Admin → Companies → Edit can hide the "Request a quote" button for this company.
            'show_request_quote' => $company->showsQuoteInApp(),
        ];

        if (!$detailed) {
            return $data;
        }

        /** @var \Illuminate\Database\Eloquent\Collection<int, Product> $productRows */
        $productRows = Product::query()
            ->where('company_id', $company->id)
            ->with(['supplier', 'specs'])
            ->get();

        $products = $productRows
            ->map(function (Product $product): array {
                return [
                    'id' => (int) $product->id,
                    'name' => $product->name,
                    'model' => $product->model,
                    'type' => $product->type,
                    'description' => $this->plainText(
                        $product->description
                    ),
                    'supplier' => $product->supplier ? [
                        'id' => (int) $product->supplier->id,
                        'name' => $product->supplier->name,
                    ] : null,
                    'specifications' => $product->specs
                        ->map(fn(ProductSpec $spec): array => [
                            'name' => $spec->spec_name,
                            'value' => $spec->spec_value,
                        ])
                        ->values()
                        ->all(),
                ];
            })
            ->values()
            ->all();

        return $data + [
            'description' => $this->plainText($company->description),
            'ar_description' => $this->plainText($company->ar_description),
            // Admin → Companies → Edit can hide these from the app: null when hidden,
            // and show_phone / show_email tell the app to hide the call / email buttons.
            'phone' => $company->showsPhoneInApp() ? $company->phone : null,
            'email' => $company->showsEmailInApp() ? $company->email : null,
            'show_phone' => $company->showsPhoneInApp(),
            'show_email' => $company->showsEmailInApp(),
            'license_number' => $company->license_number,
            // WhatsApp is a phone number too: "Hide phone" hides it as well.
            'social_links' => array_merge(
                $this->parseSocialLinks($company->social_media),
                $company->showsPhoneInApp() ? [] : ['whatsapp' => null]
            ),
            'years_experience' => null,
            'projects_completed' => null,
            'support_hours' => null,
            'products' => $products,
            'reviews' => $this->companyReviews($company->id),
        ];
    }

    /**
     * Latest visible ratings of a company, for its public page and the app.
     * Customer names are shortened ("Mohammed A.") for privacy.
     */
    public function companyReviews(int $companyId, int $limit = 10): array
    {
        /** @var \Illuminate\Database\Eloquent\Collection<int, Rating> $ratings */
        $ratings = Rating::query()
            ->visible()
            ->where('company_id', $companyId)
            ->with('customer:id,full_name,username')
            ->latest()
            ->limit($limit)
            ->get();

        $currentCustomerId = auth('sanctum')->id();

        return $ratings
            ->map(fn(Rating $rating): array => [
                'id' => (int) $rating->id,
                'is_mine' => $currentCustomerId !== null
                    && (int) $currentCustomerId === (int) $rating->customer_id,
                // Full name as-is (falls back to username); the app shows the first word only.
                'full_name' => trim((string) ($rating->customer?->full_name ?: $rating->customer?->username)) ?: null,
                'username' => $rating->customer?->username,
                // Shortened name ("Mohammed A.") for the public website.
                'customer' => $this->shortCustomerName($rating->customer),
                'rating' => (int) $rating->stars,
                'comment' => $rating->comment,
                'date' => $rating->created_at?->toDateString(),
            ])
            ->values()
            ->all();
    }

    public function ratingResponseMessages(string $key, string $lang): array
    {
        $translations = [
            'unauthenticated' => [
                'en' => 'Unauthenticated.',
                'ar' => 'يرجى تسجيل الدخول أولاً.',
            ],
            'not_found' => [
                'en' => 'Rating not found.',
                'ar' => 'لم يتم العثور على التقييم.',
            ],
            'update_success' => [
                'en' => 'Rating updated successfully.',
                'ar' => 'تم تحديث التقييم بنجاح.',
            ],
            'update_failed' => [
                'en' => 'Unable to update your rating. Please try again.',
                'ar' => 'تعذر تحديث تقييمك. يُرجى المحاولة مرة أخرى.',
            ],
            'delete_success' => [
                'en' => 'Rating deleted successfully.',
                'ar' => 'تم حذف التقييم بنجاح.',
            ],
            'delete_failed' => [
                'en' => 'Unable to delete your rating. Please try again.',
                'ar' => 'تعذر حذف تقييمك. يُرجى المحاولة مرة أخرى.',
            ],
        ];

        $messages = $translations[$key] ?? $translations['update_failed'];

        return [
            'message' => $messages[$lang] ?? $messages['en'],
            'message_en' => $messages['en'],
            'message_ar' => $messages['ar'],
        ];
    }

    public function shortCustomerName(?\App\Models\Customer $customer): string
    {
        $name = trim((string) ($customer?->full_name ?: $customer?->username));

        if ($name === '') {
            return 'Customer';
        }

        $parts = preg_split('/\s+/u', $name);

        return count($parts) > 1
            ? $parts[0] . ' ' . mb_strtoupper(mb_substr(end($parts), 0, 1)) . '.'
            : $parts[0];
    }

    public function plainText(?string $html): string
    {
        if (!$html) {
            return '';
        }

        // Keep paragraph/line breaks as spaces so words don't run together.
        $text = preg_replace('/<(br|\/p|\/div|\/li|\/h[1-6])[^>]*>/i', ' ', $html);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace("\u{00A0}", ' ', $text);

        return trim(preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Allowlist sanitizer for admin-written rich messages shown in the app.
     * Keeps basic formatting and safe links; unknown tags are unwrapped (text kept),
     * dangerous ones (script, style, iframe...) are dropped with their content.
     * Website pages can also link to site paths such as /terms?lang=en.
     */
    public static function sanitizeRichText(?string $html, bool $allowSitePaths = false): string
    {
        $html = trim((string) $html);
        if ($html === '') {
            return '';
        }

        $allowed = ['p', 'br', 'b', 'strong', 'i', 'em', 'u', 's', 'ul', 'ol', 'li', 'a', 'h3', 'h4', 'blockquote', 'small'];
        $dropWithContent = ['script', 'style', 'iframe', 'object', 'embed', 'form', 'input', 'button', 'textarea', 'select', 'svg', 'math', 'template', 'noscript', 'head', 'title', 'meta', 'link'];

        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8"><div id="__root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $dom->getElementById('__root');
        if (!$root) {
            return e(strip_tags($html));
        }

        $clean = function (\DOMNode $node) use (&$clean, $allowed, $dropWithContent, $allowSitePaths) {
            foreach (iterator_to_array($node->childNodes) as $child) {
                if ($child instanceof \DOMComment || $child instanceof \DOMProcessingInstruction) {
                    $node->removeChild($child);
                    continue;
                }
                if (!$child instanceof \DOMElement) {
                    continue;
                }

                $tag = strtolower($child->tagName);

                if (in_array($tag, $dropWithContent, true)) {
                    $node->removeChild($child);
                    continue;
                }

                $clean($child);

                if (!in_array($tag, $allowed, true)) {
                    // Unwrap: keep the text, lose the tag.
                    while ($child->firstChild) {
                        $node->insertBefore($child->firstChild, $child);
                    }
                    $node->removeChild($child);
                    continue;
                }

                $href = $tag === 'a' ? trim($child->getAttribute('href')) : '';
                foreach (iterator_to_array($child->attributes) as $attribute) {
                    $child->removeAttribute($attribute->nodeName);
                }

                if ($tag === 'a') {
                    $isSitePath = $allowSitePaths && preg_match('#^/(?![/\\\\])#', $href);

                    if ($isSitePath || preg_match('#^(https?://|mailto:|tel:|sunxfinder://)#i', $href)) {
                        $child->setAttribute('href', $href);
                    } else {
                        while ($child->firstChild) {
                            $node->insertBefore($child->firstChild, $child);
                        }
                        $node->removeChild($child);
                    }
                }
            }
        };

        $clean($root);

        $output = '';
        foreach ($root->childNodes as $child) {
            $output .= $dom->saveHTML($child);
        }

        return trim($output);
    }

    public function splitList(?string $value): array
    {
        if (!$value) {
            return [];
        }

        // English comma, Arabic comma (،), semicolons (; ؛) or new lines.
        return collect(preg_split('/[,،;؛\r\n]+/u', $value))
            ->map(fn($item) => trim($item))
            ->filter()
            ->values()
            ->all();
    }

    public function publicUrl(?string $path): ?string
    {
        $path = trim((string) $path);

        if ($path === '') {
            return null;
        }

        $originalPath = $path;

        // Older company uploads stored the host as part of logo_path. Convert local
        // company image URLs to the current host so dev/prod hostnames do not persist.
        // Keep genuinely external image URLs intact.
        if (Str::startsWith($path, ['http://', 'https://'])) {
            $urlHost = strtolower((string) parse_url($path, PHP_URL_HOST));

            // Preserve local test URLs as-is; APP_URL may use the other loopback host.
            if (in_array($urlHost, ['localhost', '127.0.0.1', '::1'], true)) {
                return $originalPath;
            }

            $urlPath = parse_url($path, PHP_URL_PATH);
            $path = is_string($urlPath) ? $urlPath : '';

            if (!Str::startsWith(ltrim($path, '/'), ['main/images/', 'company/'])) {
                return $originalPath;
            }
        }

        $relativePath = str_replace('\\', '/', ltrim($path, '/'));
        $relativePath = preg_replace('#^(?:public/)+#', '', $relativePath);

        if (!Str::startsWith($relativePath, 'main/images/')) {
            // Company logo paths without a folder are relative to main/images.
            $relativePath = 'main/images/' . $relativePath;
        }

        return asset($relativePath);
    }

    /**
     * Shrinks an uploaded image in place so its longest side is at most $maxSide px,
     * keeping the same file name and format (stored URLs stay valid).
     * Uploads can be 2 MB; a 512px logo is a few dozen KB. Never fails the upload.
     */
    public static function shrinkImage(string $path, int $maxSide = 512): void
    {
        try {
            if (!function_exists('imagecreatefromstring') || !is_file($path)) {
                return;
            }

            [$width, $height, $type] = getimagesize($path) ?: [0, 0, 0];

            if (!$width || !$height) {
                return;
            }

            $scale = min(1, $maxSide / max($width, $height));
            $newWidth = max(1, (int) round($width * $scale));
            $newHeight = max(1, (int) round($height * $scale));

            $source = imagecreatefromstring(file_get_contents($path));

            if (!$source) {
                return;
            }

            $target = imagecreatetruecolor($newWidth, $newHeight);
            imagealphablending($target, false);
            imagesavealpha($target, true);
            imagecopyresampled($target, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

            $tmp = $path . '.tmp';

            $saved = match ($type) {
                IMAGETYPE_JPEG => imagejpeg($target, $tmp, 82),
                IMAGETYPE_PNG => imagepng($target, $tmp, 9),
                IMAGETYPE_WEBP => imagewebp($target, $tmp, 82),
                default => false,
            };

            imagedestroy($source);
            imagedestroy($target);

            // Keep the original if re-encoding didn't make it smaller.
            if ($saved && filesize($tmp) < filesize($path)) {
                rename($tmp, $path);
            } elseif (is_file($tmp)) {
                unlink($tmp);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Largest upload PHP accepts on this server, in KB (upload_max_filesize / post_max_size).
     * Files above it never reach Laravel and fail as "The image failed to upload."
     */
    public static function serverUploadLimitKb(): int
    {
        $toKb = function ($value): int {
            $value = trim((string) $value);
            $number = (float) $value;

            return (int) match (strtolower(substr($value, -1))) {
                'g' => $number * 1024 * 1024,
                'm' => $number * 1024,
                'k' => $number,
                default => $number / 1024,
            };
        };

        $limits = array_filter([$toKb(ini_get('upload_max_filesize')), $toKb(ini_get('post_max_size'))]);

        return $limits ? min($limits) : 2048;
    }

    /**
     * Saves an uploaded image under public/$relativeDir as a WebP no wider than $maxWidth,
     * so the app downloads a light file. Falls back to the original format (shrunk) when
     * GD has no WebP support.
     *
     * @return array{path: string, width: ?int, height: ?int} path is relative to public/
     */
    public static function storeOptimizedImage(
        \Illuminate\Http\UploadedFile $file,
        string $relativeDir,
        int $maxWidth = 1280,
        int $quality = 80
    ): array {
        $relativeDir = trim(str_replace('\\', '/', $relativeDir), '/');
        $directory = public_path($relativeDir);

        if (!File::isDirectory($directory)) {
            File::makeDirectory($directory, 0755, true);
        }

        $baseName = now()->format('YmdHis') . '-' . Str::lower(Str::random(8));
        $info = @getimagesize($file->getRealPath()) ?: [0, 0, null];
        [$width, $height] = $info;

        // Already a WebP at the target size (the admin forms resize in the browser):
        // store it untouched; re-encoding would only lose quality.
        if (($info[2] ?? null) === IMAGETYPE_WEBP && $width > 0 && $width <= $maxWidth) {
            $fileName = $baseName . '.webp';
            $file->move($directory, $fileName);

            return ['path' => "{$relativeDir}/{$fileName}", 'width' => (int) $width, 'height' => (int) $height];
        }

        try {
            $source = function_exists('imagewebp') && $width && $height
                ? imagecreatefromstring(file_get_contents($file->getRealPath()))
                : false;

            if ($source) {
                $scale = min(1, $maxWidth / $width);
                $newWidth = max(1, (int) round($width * $scale));
                $newHeight = max(1, (int) round($height * $scale));

                $target = imagecreatetruecolor($newWidth, $newHeight);
                imagealphablending($target, false);
                imagesavealpha($target, true);
                imagecopyresampled($target, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

                $fileName = $baseName . '.webp';
                $saved = imagewebp($target, $directory . DIRECTORY_SEPARATOR . $fileName, $quality);

                imagedestroy($source);
                imagedestroy($target);

                if ($saved) {
                    return ['path' => "{$relativeDir}/{$fileName}", 'width' => $newWidth, 'height' => $newHeight];
                }
            }
        } catch (Throwable $e) {
            report($e);
        }

        // No WebP support: keep the original format, resized in place.
        $fileName = $baseName . '.' . strtolower($file->getClientOriginalExtension() ?: 'jpg');
        $file->move($directory, $fileName);
        $fullPath = $directory . DIRECTORY_SEPARATOR . $fileName;
        self::shrinkImage($fullPath, $maxWidth);
        [$width, $height] = @getimagesize($fullPath) ?: [null, null];

        return ['path' => "{$relativeDir}/{$fileName}", 'width' => $width ?: null, 'height' => $height ?: null];
    }

    public function parseSocialLinks(?string $value): array
    {
        $links = [
            'website' => null,
            'facebook' => null,
            'instagram' => null,
            'whatsapp' => null,
        ];

        if (!$value) {
            return $links;
        }

        $decoded = json_decode($value, true);

        if (is_array($decoded)) {
            foreach ($links as $key => $unused) {
                if (!empty($decoded[$key]) && is_string($decoded[$key])) {
                    $links[$key] = trim($decoded[$key]);
                }
            }

            return $links;
        }

        foreach ($this->splitList($value) as $item) {
            $url = $item;

            if (!Str::startsWith($url, ['http://', 'https://'])) {
                $url = 'https://' . ltrim($url, '/');
            }

            $host = strtolower((string) parse_url($url, PHP_URL_HOST));

            if (Str::contains($host, 'facebook')) {
                $links['facebook'] ??= $url;
            } elseif (Str::contains($host, 'instagram')) {
                $links['instagram'] ??= $url;
            } elseif (Str::contains($host, ['wa.me', 'whatsapp'])) {
                $links['whatsapp'] ??= $url;
            } else {
                $links['website'] ??= $url;
            }
        }

        return $links;
    }

    /**
     * Companies the app may show: active, verified, approved and on_app (not hidden from
     * Admin → Company Carousel). Anything else is hidden (404 on detail).
     */
    public function visibleCompanies()
    {
        return SolarCompany::query()
            ->where('status', 'approved')
            ->where('is_active', true)
            ->where('is_verified', true)
            ->where('on_app', true);
    }

    /** Arabic-Indic (٠١٢…) and Persian (۰۱۲…) digits to 0-9, e.g. ٠٩١٢٣٤٥٦٧٨ → 0912345678. */
    public function westernDigits(?string $value): ?string
    {
        return $value === null ? null : strtr($value, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);
    }

    /** Same rule as visibleCompanies(), for a company already loaded. */
    public function isCompanyVisible(?SolarCompany $company): bool
    {
        return $company !== null
            && $company->status === 'approved'
            && (bool) $company->is_active
            && (bool) $company->is_verified
            && (bool) $company->on_app;
    }

    /**
     * Builds the push title/body for a customer in the app language.
     * Supported types: offer_received, offer_updated, start_installation, project_completed, account_approved,
     * request_cancelled ($price carries the request reference), offer_withdrawn and
     * offer_price_changed ($price is an array of named placeholders per language). Otherwise
     * $price is shown as given (e.g. "1,500 SDG").
     */
    public function notificationsTemplate($customer_id, $lang, $type, $price = null): array
    {
        
        $lang = strtolower((string) $lang) === 'ar' ? 'ar' : 'en';

        $name = trim((string) \App\Models\Customer::query()->whereKey($customer_id)->value('full_name'));

        $templates = [
            'offer_received' => [
                'en' => [
                    'title' => 'New offer on your request',
                    'body' => $price !== null
                        ? 'You received a new offer of :price on your quote request.'
                        : 'You received a new offer on your quote request.',
                ],
                'ar' => [
                    'title' => 'عرض جديد على طلبك',
                    'body' => $price !== null
                        ? 'وصلك عرض سعر جديد بقيمة :price على طلبك.'
                        : 'وصلك عرض سعر جديد على طلبك.',
                ],
            ],
            'offer_updated' => [
                'en' => [
                    'title' => 'Offer updated',
                    'body' => $price !== null
                        ? 'An offer on your quote request was updated to :price.'
                        : 'An offer on your quote request was updated.',
                ],
                'ar' => [
                    'title' => 'تم تحديث عرض السعر',
                    'body' => $price !== null
                        ? 'تم تحديث عرض السعر على طلبك إلى :price.'
                        : 'تم تحديث عرض السعر على طلبك.',
                ],
            ],
            'start_installation' => [
                'en' => [
                    'title' => 'Installation started',
                    'body' => 'The installation of your solar system has started. You can follow its progress in the app.',
                ],
                'ar' => [
                    'title' => 'بدأ التركيب',
                    'body' => 'بدأ تركيب نظامك الشمسي. يمكنك متابعة مراحل التقدم من التطبيق.',
                ],
            ],
            'account_approved' => [
                'en' => [
                    'title' => 'Your account is approved',
                    'body' => 'Your SunXFinder account has been approved. You can now log in and request offers from solar companies.',
                ],
                'ar' => [
                    'title' => 'تم اعتماد حسابك',
                    'body' => 'تم اعتماد حسابك في SunXFinder. يمكنك الآن تسجيل الدخول وطلب عروض من شركات الطاقة الشمسية.',
                ],
            ],
            // :price carries the request reference here, e.g. "#Q-00031".
            'request_cancelled' => [
                'en' => [
                    'title' => 'Quote request cancelled',
                    'body' => 'Your quote request :price has been cancelled by the SunXFinder team, and any waiting offers were withdrawn. You can send a new request from the app at any time, or contact us if you have any questions.',
                ],
                'ar' => [
                    'title' => 'تم إلغاء طلب عرض السعر',
                    'body' => 'تم إلغاء طلب عرض السعر :price من قبل فريق SunXFinder، وتم سحب العروض المنتظرة. يمكنك إرسال طلب جديد من التطبيق في أي وقت، أو التواصل معنا إذا كان لديك أي استفسار.',
                ],
            ],
            // The company finished; the customer confirms the handover in the app (or reports a problem).
            // :price carries the auto-confirm period in days here.
            'handover_requested' => [
                'en' => [
                    'title' => 'Please confirm the handover',
                    'body' => 'Your installation is finished. Please confirm the handover in the app, or report a problem. If you do neither within :price days, the handover is confirmed automatically.',
                ],
                'ar' => [
                    'title' => 'يرجى تأكيد الاستلام',
                    'body' => 'اكتمل تركيب منظومتك. يرجى تأكيد الاستلام من التطبيق أو الإبلاغ عن مشكلة. إذا لم تفعل خلال :price أيام، يتم تأكيد الاستلام تلقائياً.',
                ],
            ],
            // Nobody answered within the period: confirmed automatically. :price = the period in days.
            'handover_auto_confirmed' => [
                'en' => [
                    'title' => 'Handover confirmed',
                    'body' => 'We did not hear from you within :price days, so the handover of your solar system was confirmed automatically. You can now rate the company in the app.',
                ],
                'ar' => [
                    'title' => 'تم تأكيد الاستلام',
                    'body' => 'لم يصلنا ردّك خلال :price أيام، لذلك تم تأكيد استلام منظومتك تلقائياً. يمكنك الآن تقييم الشركة من التطبيق.',
                ],
            ],
            // The company that won ended the deal (or the customer declined its new price): the
            // request is open again. $price = ['en' => [':company' => …, ':ref' => …, ':reason' => …], 'ar' => […]].
            'offer_withdrawn' => [
                'en' => [
                    'title' => 'A company withdrew from your request',
                    'body' => 'Your request :ref is open again. :company can no longer carry it out (:reason). You can choose another offer or wait for new ones.',
                ],
                'ar' => [
                    'title' => 'انسحبت شركة من طلبك',
                    'body' => 'طلبك :ref مفتوح من جديد. لم تعد :company قادرة على تنفيذه (:reason). يمكنك اختيار عرض آخر أو انتظار عروض جديدة.',
                ],
            ],
            // The company asks to change the price of the accepted offer. Placeholders :company, :ref, :old, :new, :reason.
            'offer_price_changed' => [
                'en' => [
                    'title' => 'Price change on your accepted offer',
                    'body' => 'The company :company asks to change the price of your request :ref from :old to :new (:reason). Please accept or decline in the app. If you decline, your request opens again for other offers.',
                ],
                'ar' => [
                    'title' => 'طلب تعديل سعر العرض المقبول',
                    'body' => 'تطلب شركة :company تعديل سعر طلبك :ref من :old إلى :new (:reason). يرجى القبول أو الرفض من التطبيق. إذا رفضت، يُفتح طلبك من جديد لعروض أخرى.',
                ],
            ],
            'project_completed' => [
                'en' => [
                    'title' => 'Your solar system is ready',
                    'body' => 'Your project is complete and has been handed over to you. Please rate the company in the app.',
                ],
                'ar' => [
                    'title' => 'نظامك الشمسي جاهز',
                    'body' => 'اكتمل مشروعك وتم تسليمه لك. نرجو تقييم الشركة من التطبيق.',
                ],
            ],
        ];

        $template = $templates[$type][$lang] ?? [
            'title' => $lang === 'ar' ? 'إشعار جديد' : 'New notification',
            'body' => $lang === 'ar' ? 'لديك إشعار جديد.' : 'You have a new notification.',
        ];

        // An array carries named placeholders per language, e.g. ['en' => [':company' => 'X'], 'ar' => [...]].
        $body = is_array($price)
            ? strtr($template['body'], array_map('strval', $price[$lang] ?? $price['en'] ?? []))
            : str_replace(':price', (string) $price, $template['body']);

        if ($name !== '') {
            $body = $lang === 'ar'
                ? "مرحباً {$name}، {$body}"
                : "Hi {$name}, " . lcfirst($body);
        }

        return [
            'title' => $template['title'],
            'body' => $body,
        ];
    }

    /**
     * Push notification to the customer about a new/updated offer.
     * A failed push must not fail the offer itself.
     */
    public function notifyCustomerAboutOffer(CompanyQuotation $quotation, string $type): void
    {
        if (!$quotation->customer_id) {
            return;
        }

        $price = number_format((float) $quotation->price) . ' ' . $quotation->currency;

        $this->notifyCustomer((int) $quotation->customer_id, $type, $price, 'company', (int) $quotation->quote_id);
    }

    /**
     * Push and in-app notification to the customer about their project, with its quote_id:
     * start_installation (installation started) or handover_requested (company finished,
     * the customer must confirm the handover). Saved to the inbox even without a device token.
     */
    public function notifyCustomerAboutProject(Project $project, string $type): void
    {
        if (!$project->customer_id) {
            return;
        }

        // The handover texts name the auto-confirm period.
        $detail = in_array($type, ['handover_requested', 'handover_auto_confirmed'], true) ? Project::AUTO_CONFIRM_DAYS : null;

        $this->notifyCustomer((int) $project->customer_id, $type, $detail, 'company', $project->quote_id ? (int) $project->quote_id : null);
    }

    /**
     * Adds the SunXFinder notification sound to a push message.
     * Android plays it through the channel; iOS needs the file extension.
     * FCM_SOUND=default uses the phone's normal sound (no app file needed).
     */
    public static function withNotificationSound(CloudMessage $message): CloudMessage
    {
        $sound = trim((string) config('services.fcm.sound')) ?: 'default';
        $channelId = trim((string) config('services.fcm.android_channel_id'));

        $androidNotification = ['sound' => $sound];

        // Without a channel, Android uses the app's default FCM channel.
        if ($channelId !== '') {
            $androidNotification['channel_id'] = $channelId;
        }

        return $message
            ->withAndroidConfig([
                'priority' => 'high',
                'notification' => $androidNotification,
            ])
            ->withApnsConfig([
                'payload' => [
                    'aps' => [
                        'sound' => $sound === 'default' ? 'default' : $sound . '.wav',
                    ],
                ],
            ]);
    }

    /**
     * Soft deletes a customer and everything linked to them, in one transaction:
     * quote requests, company offers on them, projects (with milestones and updates)
     * and in-app notifications get deleted_at; ratings (no soft delete) are hidden.
     * Then signs the customer out of every device. Used by admin delete and app "delete account".
     *
     * @return array{quotes: int, offers: int, projects: int}
     */
    public function archiveItem(
        \Illuminate\Database\Eloquent\Model $item,
        string $type,
        ?int $customerId = null,
        string $source = 'website'
    ): ArchivedItem {
        $attributes = $item->attributesToArray();

        // Archive useful item data without copying credentials or device tokens.
        foreach (array_keys($attributes) as $key) {
            if (preg_match('/password|token|secret|credential/i', $key)) {
                unset($attributes[$key]);
            }
        }

        $archive = ArchivedItem::withTrashed()
            ->where('customer_id', $customerId)
            ->where('type', $type)
            ->where('item_id', $item->getKey())
            ->first();

        if (!$archive) {
            $archive = new ArchivedItem([
                'customer_id' => $customerId,
                'type' => $type,
                'item_id' => $item->getKey(),
            ]);
        }

        $archive->fill([
            'data' => $attributes,
            'source' => $source,
        ]);

        if ($archive->trashed()) {
            $archive->restore();
        }

        $archive->save();

        return $archive;
    }

    /** Archive a customer quote request and soft-delete its complete quote/project history. */
    public function archiveQuoteAndRelated(Quote $quote, int $customerId, string $source = 'app'): array
    {
        return DB::transaction(function () use ($quote, $customerId, $source) {
            $quote->loadMissing('companyQuotations');
            $offers = CompanyQuotation::query()->where('quote_id', $quote->id)->get();
            $projects = Project::query()->where('quote_id', $quote->id)->get();
            $projectIds = $projects->modelKeys();
            $offerIds = $offers->modelKeys();

            $milestones = ProjectMilestone::query()->whereIn('project_id', $projectIds)->get();
            $updates = ProjectUpdate::query()->whereIn('project_id', $projectIds)->get();
            $ratings = Rating::query()
                ->where('quote_id', $quote->id)
                ->orWhereIn('project_id', $projectIds ?: [-1])
                ->orWhereIn('offer_id', $offerIds ?: [-1])
                ->get();
            $ratingAnswers = RatingAnswer::query()->whereIn('rating_id', $ratings->modelKeys())->get();

            // Save each record before marking it deleted so the archive remains recoverable.
            $this->archiveItem($quote, 'requestd_quote', $customerId, $source);
            foreach ($offers as $offer) {
                $this->archiveItem($offer, 'offer', $customerId, $source);
            }
            foreach ($projects as $project) {
                $this->archiveItem($project, 'project', $customerId, $source);
            }
            foreach ($milestones as $milestone) {
                $this->archiveItem($milestone, 'project_milestone', $customerId, $source);
            }
            foreach ($updates as $update) {
                $this->archiveItem($update, 'project_update', $customerId, $source);
            }
            foreach ($ratings as $rating) {
                $this->archiveItem($rating, 'rating', $customerId, $source);
            }
            foreach ($ratingAnswers as $answer) {
                $this->archiveItem($answer, 'rating_answer', $customerId, $source);
            }

            // Delete dependants first to preserve history and avoid foreign-key issues.
            RatingAnswer::query()->whereIn('id', $ratingAnswers->modelKeys())->delete();
            Rating::query()->whereIn('id', $ratings->modelKeys())->delete();
            ProjectMilestone::query()->whereIn('id', $milestones->modelKeys())->delete();
            ProjectUpdate::query()->whereIn('id', $updates->modelKeys())->delete();
            Project::query()->whereIn('id', $projectIds)->delete();
            Invoice::query()->whereIn('company_quotation_id', $offerIds)->delete();
            CompanyQuotation::query()->whereIn('id', $offerIds)->delete();
            $quote->delete();

            return [
                'offers' => $offers->count(),
                'projects' => $projects->count(),
                'milestones' => $milestones->count(),
                'updates' => $updates->count(),
                'ratings' => $ratings->count(),
                'rating_answers' => $ratingAnswers->count(),
            ];
        });
    }

    public function softDeleteCustomerData(\App\Models\Customer $customer, string $source = 'website'): array
    {
        $counts = DB::transaction(function () use ($customer, $source) {
            $quoteRows = Quote::query()->where('customer_id', $customer->id)->get();
            $quoteIds = $quoteRows->modelKeys();

            $projectRows = Project::query()
                ->where(function ($query) use ($customer, $quoteIds) {
                    $query->where('customer_id', $customer->id)
                        ->orWhereIn('quote_id', $quoteIds);
                })
                ->get();
            $projectIds = $projectRows->modelKeys();

            $offerRows = CompanyQuotation::query()->whereIn('quote_id', $quoteIds)->get();
            $milestoneRows = ProjectMilestone::query()->whereIn('project_id', $projectIds)->get();
            $updateRows = ProjectUpdate::query()->whereIn('project_id', $projectIds)->get();
            $notificationRows = CustomerNotification::query()->where('customer_id', $customer->id)->get();
            $ratingRows = Rating::query()->where('customer_id', $customer->id)->get();

            // Keep a recoverable snapshot of every customer-owned record before soft deletion.
            $this->archiveItem($customer, 'customer', $customer->id, $source);
            foreach ($quoteRows as $quote) {
                $this->archiveItem($quote, 'requestd_quote', $customer->id, $source);
            }
            foreach ($offerRows as $offer) {
                $this->archiveItem($offer, 'offer', $customer->id, $source);
            }
            foreach ($projectRows as $project) {
                $this->archiveItem($project, 'project', $customer->id, $source);
            }
            foreach ($milestoneRows as $milestone) {
                $this->archiveItem($milestone, 'project_milestone', $customer->id, $source);
            }
            foreach ($updateRows as $update) {
                $this->archiveItem($update, 'project_update', $customer->id, $source);
            }
            foreach ($notificationRows as $notification) {
                $this->archiveItem($notification, 'customer_notification', $customer->id, $source);
            }
            foreach ($ratingRows as $rating) {
                $this->archiveItem($rating, 'rating', $customer->id, $source);
            }

            $customer->status = 'deleted';
            $customer->is_active = false;
            $customer->save();

            // Builder delete() on SoftDeletes models only sets deleted_at.
            ProjectMilestone::query()->whereIn('project_id', $projectIds)->delete();
            ProjectUpdate::query()->whereIn('project_id', $projectIds)->delete();
            $projects = Project::query()->whereIn('id', $projectIds)->delete();

            // Company offers on this customer's requests, with their invoices.
            Invoice::query()->whereIn('quote_id', $quoteIds)->delete();
            $offers = CompanyQuotation::query()->whereIn('quote_id', $quoteIds)->delete();
            $quotes = Quote::query()->whereIn('id', $quoteIds)->delete();

            CustomerNotification::query()->where('customer_id', $customer->id)->delete();

            // Ratings have no soft delete: hide them so they leave company averages.
            Rating::query()->where('customer_id', $customer->id)->update(['is_visible' => false]);

            $customer->delete();

            return compact('quotes', 'offers', 'projects');
        });

        // A deleted account must not stay signed in or keep receiving pushes.
        $customer->tokens()->delete();
        CustomerDeviceToken::query()->where('customer_id', $customer->id)->update(['is_active' => false]);

        return $counts;
    }

    /**
     * Push notification to the customer that admin approved their account.
     * Always saved in-app: a pending customer could not log in yet, so they
     * may have no device token and will see it after their first login.
     */
    public function notifyCustomerAccountApproved(int $customerId): void
    {
        $this->notifyCustomer($customerId, 'account_approved', null, 'admin');
    }

    /**
     * Saves the notification for the customer and pushes it to their devices,
     * each in its own app language. A failed push never throws.
     * $sender: "company" (logged-in company) or "admin" (logged-in admin).
     */
    public function notifyCustomer(
        int $customerId,
        string $type,
        $price = null,
        string $sender = 'company',
        ?int $quoteId = null
    ): void {
        $en = $this->notificationsTemplate($customerId, 'en', $type, $price);
        $ar = $this->notificationsTemplate($customerId, 'ar', $type, $price);

        $data = [
            'type' => $type,
            'audience_type' => 'selected',
            'customer_ids' => [$customerId],
            'title_en' => $en['title'],
            'message_en' => $en['body'],
            'title_ar' => $ar['title'],
            'message_ar' => $ar['body'],
            'quote_id' => $quoteId,
        ];

        try {
            // Resolved here, not injected: both repositories already depend on Helper.
            if ($sender === 'admin') {
                app(AdminRepository::class)->publishNotification($data + [
                    'sender_type' => 'admin',
                    'sender_id' => auth('admin')->id(),
                ]);
            } else {
                app(CompanyRepository::class)->publishNotification($data, true);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }
}
