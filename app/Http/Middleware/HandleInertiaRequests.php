<?php

namespace App\Http\Middleware;

use App\Enums\FeedbackTicketStatus;
use App\Enums\PortfolioProjectReviewStatus;
use App\Enums\TechnicianReviewStatus;
use App\Enums\UserType;
use App\Models\FeedbackTicket;
use App\Models\PortfolioProject;
use App\Models\Technician;
use App\Services\Orders\TechnicianSlaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Storage;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * Default root template for Breeze / non-tenant Inertia pages.
     *
     * @var string
     */
    protected $rootView = 'app';

    public function rootView(Request $request): string
    {
        if (
            $request->is('tenant') || $request->is('tenant/*')
            || $request->is('platform') || $request->is('platform/*')
            || $request->is('company') || $request->is('company/*')
        ) {
            return 'app-tenant';
        }

        return 'app';
    }

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Most fields here are wrapped in closures so Inertia resolves them lazily
     * at render time. This matters because route-level middleware (notably
     * ResolveCurrentCompany) runs AFTER this global Inertia middleware, so
     * `$request->attributes['current_company']` is only available later.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $locale = app()->getLocale();
        $dashboardTranslations = trans('dashboard');
        $websiteTranslations = Lang::get('website');

        $sharedTranslations = is_array($dashboardTranslations) ? $dashboardTranslations : [];
        if (is_array($websiteTranslations)) {
            $sharedTranslations['website'] = $websiteTranslations;
        }

        return [
            ...parent::share($request),
            'auth' => [
                'user' => fn () => $this->resolveUserPayload($request),
            ],
            'userType' => fn () => $this->resolveUserType($request),
            'currentCompany' => fn () => $this->resolveCurrentCompanyPayload($request),
            'locale' => $locale,
            'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
            't' => $sharedTranslations,
            'enumLabels' => [
                'order_status' => Lang::get('enums.order_status'),
                'booking_confirmation_state' => Lang::get('enums.booking_confirmation_state'),
                'booking_confirmed_by_role' => Lang::get('enums.booking_confirmed_by_role'),
                'booking_escalation_status' => Lang::get('enums.booking_escalation_status'),
                'technician_availability' => Lang::get('enums.technician_availability'),
                'technician_review_status' => Lang::get('enums.technician_review_status'),
                'invoice_status' => Lang::get('enums.invoice_status'),
                'payment_status' => Lang::get('enums.payment_status'),
                'company_status' => Lang::get('enums.company_status'),
                'subscription_status' => Lang::get('enums.subscription_status'),
                'price_type' => Lang::get('enums.price_type'),
                'feedback_ticket_type' => Lang::get('enums.feedback_ticket_type'),
                'feedback_ticket_status' => Lang::get('enums.feedback_ticket_status'),
                'feedback_priority' => Lang::get('enums.feedback_priority'),
                'portfolio_project_review_status' => Lang::get('enums.portfolio_project_review_status'),
            ],
            'sidebarBadges' => fn () => $this->resolveSidebarBadges($request),
            'today' => now()->timezone(config('app.timezone'))->format('d-m-Y'),
            'timezone' => config('app.timezone'),
            'flash' => [
                'type' => $request->session()->get('type'),
                'message' => $request->session()->get('message'),
                'params' => $request->session()->get('params'),
            ],
            'settings' => [
                'sidebar_bg' => 'sidebar-dark-primary',
            ],
        ];
    }

    /**
     * @return array<string, int>
     */
    private function resolveSidebarBadges(Request $request): array
    {
        $user = $request->user();
        if ($user === null) {
            return [];
        }

        if ($user->isPlatformAdmin()) {
            $badges = [];

            if ($user->hasPermission('technician_reviews.view')) {
                $badges['pendingTechnicianReviews'] = Technician::query()
                    ->whereIn('review_status', TechnicianReviewStatus::actionableValues())
                    ->count();
            }

            if ($user->hasAnyPermission(['portfolio_reviews.view', 'portfolio.manage'])) {
                $badges['pendingPortfolioReviews'] = PortfolioProject::query()
                    ->where('review_status', PortfolioProjectReviewStatus::Pending->value)
                    ->count();
            }

            if ($user->hasAnyPermission(['feedback.view', 'complaints.manage'])) {
                $badges['openFeedbackTickets'] = FeedbackTicket::query()
                    ->where('status', FeedbackTicketStatus::Open->value)
                    ->count();
            }

            $badges['activeTechnicianDelays'] = app(TechnicianSlaService::class)->activeDelayCount();

            return $badges;
        }

        if ($user->isCompanyUser()) {
            $company = $request->attributes->get('current_company');
            $companyId = $company?->getKey();
            $openFeedbackTickets = 0;
            $activeTechnicianDelays = 0;

            if ($companyId !== null && $user->hasAnyPermission(['feedback.view', 'complaints.manage'], $companyId)) {
                $openFeedbackTickets = FeedbackTicket::query()
                    ->where('company_id', $companyId)
                    ->where('status', FeedbackTicketStatus::Open->value)
                    ->count();
            }

            if ($companyId !== null && $user->hasAnyPermission(['orders.view', 'reports.view'], $companyId)) {
                $activeTechnicianDelays = app(TechnicianSlaService::class)->activeDelayCount((int) $companyId);
            }

            return [
                'pendingTechnicianReviews' => 0,
                'pendingPortfolioReviews' => 0,
                'openFeedbackTickets' => $openFeedbackTickets,
                'activeTechnicianDelays' => $activeTechnicianDelays,
            ];
        }

        return [
            'pendingTechnicianReviews' => 0,
            'pendingPortfolioReviews' => 0,
            'openFeedbackTickets' => 0,
            'activeTechnicianDelays' => 0,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolveUserPayload(Request $request): ?array
    {
        $user = $request->user();
        if ($user === null) {
            return null;
        }

        $permissionCompanyId = $request->attributes->get('current_company')?->getKey();

        return [
            'id' => $user->id,
            'ulid' => $user->ulid,
            'name' => $user->name,
            'name_ar' => $user->name_ar,
            'name_en' => $user->name_en,
            'email' => $user->email,
            'phone' => $user->phone,
            'type' => $user->type instanceof UserType ? $user->type->value : null,
            'tenant' => config('app.name'),
            'permissions' => $user->permissionKeys($permissionCompanyId),
        ];
    }

    private function resolveUserType(Request $request): ?string
    {
        $user = $request->user();
        if ($user === null) {
            return null;
        }

        return $user->type instanceof UserType ? $user->type->value : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolveCurrentCompanyPayload(Request $request): ?array
    {
        if (! $request->attributes->has('current_company')) {
            return null;
        }

        $company = $request->attributes->get('current_company');
        if ($company === null) {
            return null;
        }

        $logoUrl = null;
        if (! empty($company->logo_path)) {
            try {
                $logoUrl = Storage::disk('public')->url($company->logo_path);
            } catch (\Throwable) {
                $logoUrl = null;
            }
        }

        return [
            'id' => $company->id,
            'ulid' => $company->ulid,
            'display_name' => $company->localized('name'),
            'logo_url' => $logoUrl,
            'status' => $company->status?->value,
            'subscription_status' => $company->subscription_status?->value,
        ];
    }
}
