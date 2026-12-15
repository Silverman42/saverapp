<?php

namespace App\Http\Middleware;

use App\Models\BusinessProfile;
use App\Services\AuthorizationService;
use App\Services\BusinessSettings;
use App\Services\PlatformState;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();
        $logoReference = app(BusinessSettings::class)->publishedLogoReference();

        return [
            ...parent::share($request),
            'platform' => app(PlatformState::class)->publicStatus(),
            'name' => BusinessProfile::current()->display_name,
            'branding' => [
                'logoUrl' => $logoReference ? route('business-logo.published', $logoReference, false) : null,
            ],
            'auth' => [
                'user' => $user,
                'permissions' => $user ? app(AuthorizationService::class)->effectivePermissionCodes($user) : [],
            ],
            'features' => ['collections' => (bool) config('collections.enabled'), 'notifications' => (bool) config('notifications.enabled')],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }
}
