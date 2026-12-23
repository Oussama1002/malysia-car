<?php

namespace App\Providers;

use App\Models\DepreciationLine;
use App\Models\Expense;
use App\Models\FixedAsset;
use App\Models\FixedChargePayment;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\SubRentalPayment;
use App\Models\WalletTransaction;
use App\Observers\DepreciationAccountingObserver;
use App\Observers\ExpenseAccountingObserver;
use App\Observers\FixedAssetAccountingObserver;
use App\Observers\FixedChargePaymentAccountingObserver;
use App\Observers\InvoiceAccountingObserver;
use App\Observers\PaymentAccountingObserver;
use App\Observers\SubRentalPaymentAccountingObserver;
use App\Observers\WalletTransactionAccountingObserver;
use App\Services\DocumentReader\GoogleVisionOcrProvider;
use App\Services\DocumentReader\OcrProviderInterface;
use App\Services\DocumentReader\TesseractOcrProvider;
use App\Services\Sms\ExternalSmsProviderStub;
use App\Services\Sms\LogSmsProvider;
use App\Services\Sms\SmsProviderInterface;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(SmsProviderInterface::class, function () {
            return match ((string) config('notifications.sms.provider', 'log')) {
                'external' => new ExternalSmsProviderStub(),
                default => new LogSmsProvider(),
            };
        });

        $this->app->singleton(OcrProviderInterface::class, function () {
            $tesseract = new TesseractOcrProvider(
                tesseractBin: (string) config('document_reader.tesseract.bin', 'tesseract'),
                pdftoppmBin: (string) config('document_reader.tesseract.pdftoppm_bin', 'pdftoppm'),
                defaultLang: (string) config('document_reader.tesseract.lang', 'fra+eng'),
                timeoutSeconds: (int) config('document_reader.tesseract.timeout', 120),
            );

            // Google Vision when selected — with Tesseract kept as the automatic
            // fallback so a bad key / network issue never breaks OCR entirely.
            if ((string) config('document_reader.provider') === 'google_vision') {
                return new GoogleVisionOcrProvider(
                    apiKey: (string) config('document_reader.google_vision.api_key', ''),
                    endpoint: (string) config('document_reader.google_vision.endpoint', 'https://vision.googleapis.com/v1'),
                    timeoutSeconds: (int) config('document_reader.google_vision.timeout', 120),
                    maxPdfPages: (int) config('document_reader.google_vision.max_pdf_pages', 5),
                    fallback: $tesseract,
                );
            }

            return $tesseract;
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // UI 100 % francophone : on force la locale pour que les messages de
        // validation (et autres chaînes traduites) sortent en français, quelle
        // que soit la valeur d'APP_LOCALE dans l'environnement.
        $this->app->setLocale('fr');

        // Short-alias morph map so audit_logs.entity_type and
        // app_notifications.entity_type never store a full "App\\Models\\…"
        // class name. The audit filter dropdown and the AuditTrailPresenter
        // both key off these short codes; keeping both encodings in the same
        // column (QA 2026-11-24 M8) made half of audit history invisible.
        Relation::enforceMorphMap([
            'contract' => \App\Models\Contract::class,
            'reservation' => \App\Models\Reservation::class,
            'payment' => \App\Models\Payment::class,
            'customer' => \App\Models\Customer::class,
            'vehicle' => \App\Models\Vehicle::class,
            'invoice' => \App\Models\Invoice::class,
            'mission' => \App\Models\Mission::class,
            'user' => \App\Models\User::class,
            'notification' => \App\Models\Notification::class,
            'website_lead' => \App\Models\WebsiteLead::class,
            'kyc_case' => \App\Models\CustomerKycCase::class,
            'credit_application' => \App\Models\CreditApplication::class,
            'arrears_case' => \App\Models\ArrearsCase::class,
            'signature_envelope' => \App\Models\SignatureEnvelope::class,
            'entity_attachment' => \App\Models\EntityAttachment::class,
            'supplier_agency' => \App\Models\SupplierAgency::class,
            'sub_rental_contract' => \App\Models\SubRentalContract::class,
            'sub_rental_payment' => \App\Models\SubRentalPayment::class,
            'vehicle_swap_request' => \App\Models\VehicleSwapRequest::class,
            'vehicle_maintenance_plan' => \App\Models\VehicleMaintenancePlan::class,
            'vehicle_movement' => \App\Models\VehicleMovement::class,
            'franchise_rule' => \App\Models\FranchiseRule::class,
            'contract_deposit' => \App\Models\ContractDeposit::class,
            // Every other model, snake_case of the class name. The map is
            // enforced: an unlisted model throws on getMorphClass(), which
            // AuditLogger swallows (the audit row is silently lost) and
            // NotificationService does not (500). MorphMapCoverageTest
            // fails when a new model is added without an alias here.
            'accident_document' => \App\Models\AccidentDocument::class,
            'accident_history' => \App\Models\AccidentHistory::class,
            'accounting_account' => \App\Models\AccountingAccount::class,
            'accounting_entry' => \App\Models\AccountingEntry::class,
            'accounting_entry_line' => \App\Models\AccountingEntryLine::class,
            'accounting_journal' => \App\Models\AccountingJournal::class,
            'accounting_setting' => \App\Models\AccountingSetting::class,
            'ai_prediction' => \App\Models\AiPrediction::class,
            'arrears_action' => \App\Models\ArrearsAction::class,
            'audit_log' => \App\Models\AuditLog::class,
            'bank_account' => \App\Models\BankAccount::class,
            'bank_statement_line' => \App\Models\BankStatementLine::class,
            'bank_transaction' => \App\Models\BankTransaction::class,
            'branch' => \App\Models\Branch::class,
            'chat_message' => \App\Models\ChatMessage::class,
            'company' => \App\Models\Company::class,
            'company_setting' => \App\Models\CompanySetting::class,
            'compliance_alert' => \App\Models\ComplianceAlert::class,
            'contract_history' => \App\Models\ContractHistory::class,
            'contract_installment' => \App\Models\ContractInstallment::class,
            'contract_signature' => \App\Models\ContractSignature::class,
            'contract_template' => \App\Models\ContractTemplate::class,
            'credit_application_decision' => \App\Models\CreditApplicationDecision::class,
            'credit_score' => \App\Models\CreditScore::class,
            'customer_address' => \App\Models\CustomerAddress::class,
            'customer_bank_account' => \App\Models\CustomerBankAccount::class,
            'customer_blacklist_entry' => \App\Models\CustomerBlacklistEntry::class,
            'customer_company_profile' => \App\Models\CustomerCompanyProfile::class,
            'customer_contact' => \App\Models\CustomerContact::class,
            'customer_employment_profile' => \App\Models\CustomerEmploymentProfile::class,
            'customer_individual_profile' => \App\Models\CustomerIndividualProfile::class,
            'customer_kyc_document' => \App\Models\CustomerKycDocument::class,
            'customer_note' => \App\Models\CustomerNote::class,
            'customer_wallet' => \App\Models\CustomerWallet::class,
            'depreciation_line' => \App\Models\DepreciationLine::class,
            'expense' => \App\Models\Expense::class,
            'expense_supplier' => \App\Models\ExpenseSupplier::class,
            'field_mission_issue' => \App\Models\FieldMissionIssue::class,
            'field_mission_signature' => \App\Models\FieldMissionSignature::class,
            'field_vehicle_inspection' => \App\Models\FieldVehicleInspection::class,
            'file' => \App\Models\File::class,
            'fiscal_period' => \App\Models\FiscalPeriod::class,
            'fiscal_year' => \App\Models\FiscalYear::class,
            'fixed_asset' => \App\Models\FixedAsset::class,
            'fixed_charge' => \App\Models\FixedCharge::class,
            'fixed_charge_payment' => \App\Models\FixedChargePayment::class,
            'generated_document' => \App\Models\GeneratedDocument::class,
            'geofence' => \App\Models\Geofence::class,
            'gps_alert' => \App\Models\GpsAlert::class,
            'gps_device' => \App\Models\GpsDevice::class,
            'gps_ingestion_event' => \App\Models\GpsIngestionEvent::class,
            'gps_position' => \App\Models\GpsPosition::class,
            'gps_provider' => \App\Models\GpsProvider::class,
            'insurance_claim' => \App\Models\InsuranceClaim::class,
            'invoice_line' => \App\Models\InvoiceLine::class,
            'legal_case' => \App\Models\LegalCase::class,
            'login_history' => \App\Models\LoginHistory::class,
            'maintenance_alert' => \App\Models\MaintenanceAlert::class,
            'mission_checklist_item' => \App\Models\MissionChecklistItem::class,
            'mission_photo' => \App\Models\MissionPhoto::class,
            'mobile_login_request' => \App\Models\MobileLoginRequest::class,
            'notification_delivery' => \App\Models\NotificationDelivery::class,
            'notification_template' => \App\Models\NotificationTemplate::class,
            'payment_allocation' => \App\Models\PaymentAllocation::class,
            'permission' => \App\Models\Permission::class,
            'reader_document' => \App\Models\ReaderDocument::class,
            'reader_document_extraction' => \App\Models\ReaderDocumentExtraction::class,
            'rental_damage_report' => \App\Models\RentalDamageReport::class,
            'rental_extension' => \App\Models\RentalExtension::class,
            'rental_handover_report' => \App\Models\RentalHandoverReport::class,
            'repossession_order' => \App\Models\RepossessionOrder::class,
            'reservation_driver' => \App\Models\ReservationDriver::class,
            'role' => \App\Models\Role::class,
            'saved_location' => \App\Models\SavedLocation::class,
            'signature_event' => \App\Models\SignatureEvent::class,
            'signature_provider' => \App\Models\SignatureProvider::class,
            'signature_request' => \App\Models\SignatureRequest::class,
            'signature_signer' => \App\Models\SignatureSigner::class,
            'sub_rental_return_report' => \App\Models\SubRentalReturnReport::class,
            'tax' => \App\Models\Tax::class,
            'trip' => \App\Models\Trip::class,
            'used_car_listing' => \App\Models\UsedCarListing::class,
            'used_car_sale' => \App\Models\UsedCarSale::class,
            'used_car_valuation' => \App\Models\UsedCarValuation::class,
            'vehicle_accident' => \App\Models\VehicleAccident::class,
            'vehicle_brand' => \App\Models\VehicleBrand::class,
            'vehicle_cost_profile' => \App\Models\VehicleCostProfile::class,
            'vehicle_document' => \App\Models\VehicleDocument::class,
            'vehicle_insurance_policy' => \App\Models\VehicleInsurancePolicy::class,
            'vehicle_maintenance_event' => \App\Models\VehicleMaintenanceEvent::class,
            'vehicle_model' => \App\Models\VehicleModel::class,
            'vehicle_odometer_reading' => \App\Models\VehicleOdometerReading::class,
            'vehicle_ownership_transfer' => \App\Models\VehicleOwnershipTransfer::class,
            'vehicle_repair' => \App\Models\VehicleRepair::class,
            'vehicle_status_history' => \App\Models\VehicleStatusHistory::class,
            'vehicle_technical_inspection' => \App\Models\VehicleTechnicalInspection::class,
            'wallet_transaction' => \App\Models\WalletTransaction::class,
        ]);

        Invoice::observe(InvoiceAccountingObserver::class);
        Payment::observe(PaymentAccountingObserver::class);
        DepreciationLine::observe(DepreciationAccountingObserver::class);
        FixedAsset::observe(FixedAssetAccountingObserver::class);
        Expense::observe(ExpenseAccountingObserver::class);
        FixedChargePayment::observe(FixedChargePaymentAccountingObserver::class);
        SubRentalPayment::observe(SubRentalPaymentAccountingObserver::class);
        WalletTransaction::observe(WalletTransactionAccountingObserver::class);

        RateLimiter::for('login', function (Request $request) {
            $email = (string) $request->input('email', '');

            return Limit::perMinute(20)->by($request->ip().'|'.$email);
        });
    }
}
