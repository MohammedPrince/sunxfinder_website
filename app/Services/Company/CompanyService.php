<?php

namespace App\Services\Company;

use App\Helpers\Helper;
use App\Models\CompanyQuotation;
use App\Models\Invoice;
use App\Models\PackageOffer;
use App\Models\Product;
use App\Models\Project;
use App\Models\Quote;
use App\Models\Supplier;
use App\Repositories\Company\CompanyRepository;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CompanyService
{
    protected $companyRepository;

    public function __construct(CompanyRepository $companyRepository)
    {
        $this->companyRepository = $companyRepository;
    }

    public function getDashboardData(): array
    {
        return $this->companyRepository->getDashboardData();
    }

    public function getTopbarData(): array
    {
        return $this->companyRepository->getTopbarData();
    }

    public function getCompanyReportsData(array $filters): array
    {
        return $this->companyRepository->getCompanyReportsData($filters);
    }

    public function getCompanyReportExport(string $section, array $filters): array
    {
        return $this->companyRepository->getCompanyReportExport($section, $filters);
    }

    public function markJourneySeen(\App\Models\SolarCompany $company): bool
    {
        return $this->companyRepository->markJourneySeen($company);
    }

    public function companyEmailExists(string $email): bool
    {
        return $this->companyRepository->companyEmailExists($email);
    }

    public function sendPasswordResetOtp(string $email, string $locale = 'en'): array
    {
        return $this->companyRepository->sendPasswordResetOtp($email, $locale);
    }

    public function resetPasswordWithOtp(string $email, string $code, string $password): array
    {
        return $this->companyRepository->resetPasswordWithOtp($email, $code, $password);
    }

    //Company profile managment START
    public function getCompany(int $id): array
    {
        return $this->companyRepository->getCompany($id);
    }

    public function updateCompanyProfile(int $id, array $data): array
    {
        return $this->companyRepository->updateCompanyProfile($id, $data);
    }

    public function list(int $companyId, array $filters = []): LengthAwarePaginator
    {
        return $this->companyRepository->paginateForCompany($companyId, $filters);
    }

    public function find(int $companyId, int $productId): Product
    {
        return $this->companyRepository->findForCompany($companyId, $productId);
    }

    public function suppliers()
    {
        return Supplier::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get();
    }

    public function save(
        int $companyId,
        array $data,
        ?int $productId = null
    ): Product {
        // Only select an active supplier from the admin-managed catalogue.
        $supplierExists = Supplier::query()
            ->whereKey($data['supplier_id'])
            ->where('is_active', true)
            ->exists();

        if (!$supplierExists) {
            throw ValidationException::withMessages([
                'supplier_id' => 'Please select a valid supplier.',
            ]);
        }

        return DB::transaction(function () use ($companyId, $data, $productId) {
            $specs = $data['specs'] ?? [];
            unset($data['specs']);

            $product = $productId
                ? $this->companyRepository->updateForCompany(
                    $companyId,
                    $productId,
                    $data
                )
                : $this->companyRepository->createForCompany(
                    $companyId,
                    $data
                );

            // Reconcile the product's name/value specifications.
            foreach ($product->specs as $spec) {
                app(Helper::class)->archiveItem($spec, 'product_spec', null, 'website');
            }
            $product->specs()->delete();

            foreach ($specs as $spec) {
                if (trim($spec['name'] ?? '') === '') {
                    continue;
                }

                // Manual assignment avoids depending on Model::create().
                $item = new \App\Models\ProductSpec();
                $item->product_id = $product->id;
                $item->spec_name = trim($spec['name']);
                $item->spec_value = trim($spec['value'] ?? '');
                $item->save();
            }

            return $product->load(['supplier', 'specs']);
        });
    }

    public function delete(int $companyId, int $productId): bool
    {
        return $this->companyRepository->deleteForCompany(
            $companyId,
            $productId
        );
    }

    //Company profile END


    //Quote Requests Start
    public function getQuoteRequests(array $filters = [])
    {
        return $this->companyRepository->getQuoteRequests($filters);
    }

    public function getQuoteRequestMetrics(): array
    {
        return $this->companyRepository->getQuoteRequestMetrics();
    }

    public function getQuoteRequestById(int $id): ?Quote
    {
        return $this->companyRepository->getQuoteRequestById($id);
    }

    public function getQuoteRequestCount(): int
    {
        return $this->companyRepository->getQuoteRequestCount();
    }

    public function submitQuoteOffer(int $quoteId, array $data): CompanyQuotation
    {
        return $this->companyRepository->submitQuoteOffer($quoteId, $data);
    }

    public function getCompanyQuotationForQuote(int $quoteId): ?CompanyQuotation
    {
        return $this->companyRepository->getCompanyQuotationForQuote($quoteId);
    }

    public function getLastOfferTerms(): ?array
    {
        return $this->companyRepository->getLastOfferTerms();
    }

    public function getQuoteInvoice(int $quoteId): ?Invoice
    {
        return $this->companyRepository->getQuoteInvoice($quoteId);
    }

    public function getCompanyInvoices(array $filters = []): LengthAwarePaginator
    {
        return $this->companyRepository->getCompanyInvoices($filters);
    }

    public function deleteCompanyInvoice(int $invoiceId): array
    {
        return $this->companyRepository->deleteCompanyInvoice($invoiceId);
    }

    public function getProjectForQuote(int $quoteId): ?Project
    {
        return $this->companyRepository->getProjectForQuote($quoteId);
    }

    public function getCompetingOfferCount(int $quoteId): int
    {
        return $this->companyRepository->getCompetingOfferCount($quoteId);
    }

    //Quote Requests End

    //Package Offers Start

    public function getCompanyProductOptions(): \Illuminate\Support\Collection
    {
        return $this->companyRepository->getCompanyProductOptions();
    }

    public function getPackageOffers(array $filters = []): LengthAwarePaginator
    {
        return $this->companyRepository->getPackageOffers($filters);
    }

    public function findPackageOffer(int $id): PackageOffer
    {
        return $this->companyRepository->findPackageOffer($id);
    }

    public function getPackageOfferDetails(int $id): array
    {
        return $this->companyRepository->getPackageOfferDetails($id);
    }

    public function savePackageOffer(array $data, ?int $id = null, ?\Illuminate\Http\UploadedFile $image = null): PackageOffer
    {
        return $this->companyRepository->savePackageOffer($data, $id, $image);
    }

    public function getOfferRecipients(): \Illuminate\Support\Collection
    {
        return $this->companyRepository->getOfferRecipients();
    }

    public function closePackageOffer(int $id): PackageOffer
    {
        return $this->companyRepository->closePackageOffer($id);
    }

    public function deletePackageOffer(int $id): array
    {
        return $this->companyRepository->deletePackageOffer($id);
    }

    public function sendPackageOffer(int $id, array $data): array
    {
        $notification = $this->companyRepository->sendPackageOffer($id, $data);

        return [
            'success' => true,
            'message' => __('company/messages.package_offers.sent', ['count' => $notification->recipients()->count()]),
        ];
    }

    public function getPackageOfferForQuote(Quote $quote): ?PackageOffer
    {
        return $this->companyRepository->getPackageOfferForQuote($quote);
    }

    //Package Offers End

    //Notifications Start
    public function publishNotification(array $data): array
    {
        $notification = $this->companyRepository->publishNotification($data);

        return [
            'success' => true,
            'message' => app()->getLocale() === 'ar'
                ? 'تم إرسال الإشعار بنجاح.'
                : 'Notification sent successfully.',
            'notification_id' => $notification->id,
        ];
    }

    public function getNotifications(array $filters = []): array
    {
        return $this->companyRepository->getNotifications($filters);
    }

    public function getCompanyAds(): array
    {
        return $this->companyRepository->getCompanyAds();
    }

    public function requestAd(array $data, ?\Illuminate\Http\UploadedFile $artwork): \App\Models\AdSale
    {
        return $this->companyRepository->requestAd($data, $artwork);
    }

    public function cancelAdRequest(int $id): array
    {
        return $this->companyRepository->cancelAdRequest($id);
    }

    public function getCompanyAdReport(string $month): array
    {
        return $this->companyRepository->getCompanyAdReport($month);
    }

    public function getNotificationFormData(): array
    {
        return $this->companyRepository->getNotificationFormData();
    }

    public function getNotificationDetails(int $id): array
    {
        return $this->companyRepository->getNotificationDetails($id);
    }

    public function deleteNotification(int $id): array
    {
        return $this->companyRepository->deleteNotification($id);
    }
    //Notifications End

    //Ratings Start
    public function getCompanyCustomers(array $filters = []): LengthAwarePaginator
    {
        return $this->companyRepository->getCompanyCustomers($filters);
    }

    public function getCompanyCustomerIds(): array
    {
        return $this->companyRepository->getCompanyCustomerIds();
    }

    public function getCompanyCustomerSummary(): array
    {
        return $this->companyRepository->getCompanyCustomerSummary();
    }

    public function getCompanyRatings(array $filters = []): LengthAwarePaginator
    {
        return $this->companyRepository->getCompanyRatings($filters);
    }

    public function getCompanyRatingSummary(): array
    {
        return $this->companyRepository->getCompanyRatingSummary();
    }
    //Ratings End
}
