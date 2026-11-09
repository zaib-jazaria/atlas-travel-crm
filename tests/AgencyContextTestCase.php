<?php

namespace Tests;

use App\Http\Middleware\EnsureAtlasCompany;
use App\Http\Middleware\EnsureAtlasPermissions;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

abstract class AgencyContextTestCase extends TestCase
{
    protected TwoAgencyFixture $agencies;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agencies = TwoAgencyFixture::create();
    }

    /**
     * Run the real company/permission middleware without loading unrelated dashboards.
     * This probes authorization decisions; it is not an authentication or concurrency test.
     *
     * @return array{status: int, reason: ?string, company: ?string, role: ?string, label: ?string, permissions: list<string>}
     */
    protected function contextFor(string $user, ?string $agency = null): array
    {
        $request = Request::create('/dashboard');
        $session = app('session')->driver();
        $session->flush();
        if ($agency !== null) {
            $session->put('atlas_account_book_id', $this->agencies->id($agency));
        }
        $request->setLaravelSession($session);
        $route = (new Route('GET', 'dashboard', fn () => null))->name('dashboard');
        $request->setRouteResolver(fn () => $route);
        app()->instance('request', $request);
        $request->setUserResolver(fn () => $this->agencies->user($user));
        $status = 200;
        $reason = null;
        try {
            $response = app(EnsureAtlasCompany::class)->handle($request,
                fn (Request $request): Response => app(EnsureAtlasPermissions::class)->handle($request,
                    fn (): Response => new Response));
            $status = $response->getStatusCode();
        } catch (HttpExceptionInterface $exception) {
            $status = $exception->getStatusCode();
            $reason = $exception->getMessage();
        }

        return ['status' => $status, 'reason' => $reason, 'company' => $request->attributes->get('atlas.company')?->id,
            'role' => $request->attributes->get('atlas.role'), 'label' => $request->attributes->get('atlas.role_label'),
            'permissions' => $request->attributes->get('atlas.permissions', [])];
    }
}
