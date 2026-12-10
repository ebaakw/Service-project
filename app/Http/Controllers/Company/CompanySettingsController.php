<?php

namespace App\Http\Controllers\Company;

use App\Enums\SettingValueType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Company\StoreCompanyLogoRequest;
use App\Http\Requests\Company\UpdateCompanySettingsRequest;
use App\Models\Company;
use App\Services\Media\MediaUploadService;
use App\Services\Orders\BookingConfirmationService;
use App\Services\Orders\TechnicianSlaService;
use App\Services\Settings\SettingsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

class CompanySettingsController extends Controller
{
    public function edit(SettingsService $settings, TechnicianSlaService $sla): Response
    {
        $company = current_company();
        abort_if($company === null, 403);
        $this->authorize('update', $company);

        $acceptOverride = $settings->getCompanyRaw($company, 'technician_accept_sla_minutes');
        $companyConfirmationOverride = $settings->getCompanyRaw($company, 'company_confirmation_sla_minutes');
        $arrivalOverride = $settings->getCompanyRaw($company, 'technician_arrival_sla_minutes');
        $jobDurationOverride = $settings->getCompanyRaw($company, 'default_job_duration_minutes');
        $platformJobDuration = (int) $settings->getGlobal('default_job_duration_minutes', 60);
        $bookingConfirmation = app(BookingConfirmationService::class);
        $effectiveJobDuration = (int) $settings->getForCompany(
            'default_job_duration_minutes',
            $company,
            $platformJobDuration > 0 ? $platformJobDuration : 60
        );

        return Inertia::render('Company/Settings/Edit', [
            'company' => [
                'id' => $company->id,
                'name' => $company->name,
                'name_ar' => $company->name_ar,
                'name_en' => $company->name_en,
                'short_description_ar' => $company->short_description_ar,
                'short_description_en' => $company->short_description_en,
                'description_ar' => $company->description_ar,
                'description_en' => $company->description_en,
                'warranty_note_ar' => $company->warranty_note_ar,
                'warranty_note_en' => $company->warranty_note_en,
                'phone' => $company->phone,
                'email' => $company->email,
                'default_inspection_fee' => $company->default_inspection_fee !== null
                    ? (string) $company->default_inspection_fee
                    : null,
                'logo_path' => $company->logo_path,
                'logo_url' => $company->logo_path
                    ? Storage::disk('public')->url($company->logo_path)
                    : null,
            ],
            'sla' => [
                'technician_accept_sla_minutes' => $acceptOverride !== null ? (int) $acceptOverride : null,
                'company_confirmation_sla_minutes' => $companyConfirmationOverride !== null ? (int) $companyConfirmationOverride : null,
                'technician_arrival_sla_minutes' => $arrivalOverride !== null ? (int) $arrivalOverride : null,
                'default_job_duration_minutes' => $jobDurationOverride !== null ? (int) $jobDurationOverride : null,
                'effective_accept_minutes' => $sla->acceptSlaMinutes($company),
                'effective_company_confirmation_minutes' => $bookingConfirmation->companyConfirmationSlaMinutes($company),
                'effective_arrival_minutes' => $sla->arrivalSlaMinutes($company),
                'effective_job_duration_minutes' => $effectiveJobDuration > 0 ? $effectiveJobDuration : 60,
                'platform_accept_minutes' => $sla->acceptSlaMinutes(null),
                'platform_company_confirmation_minutes' => $bookingConfirmation->companyConfirmationSlaMinutes(null),
                'platform_arrival_minutes' => $sla->arrivalSlaMinutes(null),
                'platform_job_duration_minutes' => $platformJobDuration > 0 ? $platformJobDuration : 60,
                'accept_overridden' => $settings->companyHasOverride($company, 'technician_accept_sla_minutes'),
                'company_confirmation_overridden' => $settings->companyHasOverride($company, 'company_confirmation_sla_minutes'),
                'arrival_overridden' => $settings->companyHasOverride($company, 'technician_arrival_sla_minutes'),
                'job_duration_overridden' => $settings->companyHasOverride($company, 'default_job_duration_minutes'),
            ],
        ]);
    }

    public function update(UpdateCompanySettingsRequest $request, SettingsService $settings): RedirectResponse
    {
        $company = current_company();
        abort_if($company === null, 403);
        $this->authorize('update', $company);

        $data = $request->validated('company');
        $data['name'] = $data['name_ar'] ?: ($data['name_en'] ?? $company->name);
        $data['short_description'] = ($data['short_description_ar'] ?? null)
            ?: ($data['short_description_en'] ?? null);
        $data['description'] = ($data['description_ar'] ?? null)
            ?: ($data['description_en'] ?? null);

        $company->update($data);

        $slaInput = $request->validated('sla') ?? [];
        $this->persistCompanySla(
            $settings,
            $company,
            'technician_accept_sla_minutes',
            $slaInput['technician_accept_sla_minutes'] ?? null,
            'Minutes allowed for technician booking confirmation before company alert'
        );
        $this->persistCompanySla(
            $settings,
            $company,
            'company_confirmation_sla_minutes',
            $slaInput['company_confirmation_sla_minutes'] ?? null,
            'Minutes allowed for company processing before platform escalation'
        );
        $this->persistCompanySla(
            $settings,
            $company,
            'technician_arrival_sla_minutes',
            $slaInput['technician_arrival_sla_minutes'] ?? null,
            'Minutes allowed for technician to arrive after acceptance'
        );
        $this->persistCompanySla(
            $settings,
            $company,
            'default_job_duration_minutes',
            $slaInput['default_job_duration_minutes'] ?? null,
            'Default estimated job duration in minutes for technician queue wait estimates'
        );

        return redirect()
            ->route('company.settings.edit')
            ->with('message', 'Settings updated.');
    }

    public function uploadLogo(StoreCompanyLogoRequest $request, MediaUploadService $media): RedirectResponse
    {
        $company = current_company();
        abort_if($company === null, 403);
        $this->authorize('update', $company);

        $media->storeCompanyLogo($company, $request->file('logo'));

        return redirect()
            ->route('company.settings.edit')
            ->with('message', 'Logo updated.');
    }

    private function persistCompanySla(
        SettingsService $settings,
        Company $company,
        string $key,
        mixed $value,
        string $description,
    ): void {
        if ($value === null || $value === '') {
            $settings->forgetForCompany($company, $key);

            return;
        }

        $settings->setForCompany(
            $company,
            $key,
            (int) $value,
            SettingValueType::Number,
            'orders',
            $description,
        );
    }
}
