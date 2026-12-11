<?php

declare(strict_types=1);

namespace App\Core;

use App\Auth\AuthService;
use App\Auth\InvitationRepository;
use App\Auth\SessionIssuer;
use App\Auth\GoogleTokenVerifier;
use App\Auth\AuthIdentityRepository;
use App\Auth\PasswordCredentialRepository;
use App\Auth\AuthMethodService;
use App\Auth\PasskeyRepository;
use App\Auth\PasskeyService;
use App\Controllers\PasskeyController;
use App\Security\WebAuthnRelyingParty;
use App\Controllers\AuditLogController;
use App\Controllers\InvitationController;
use App\Controllers\SessionController;
use App\Controllers\PasswordResetController;
use App\Controllers\HealthController;
use App\Controllers\ProfileController;
use App\Controllers\PrivacyStatusController;
use App\Controllers\VaultController;
use App\Controllers\QuickUnlockController;
use App\Controllers\EncryptedRecordController;
use App\Database\Connection;
use App\Http\RequestOrigin;
use App\Http\SecurityHeaders;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Http\Router;
use App\Mail\Mailer;
use App\Monitoring\ErrorReporter;
use App\Monitoring\ProxyTrustMonitor;
use App\Monitoring\StructuredLogger;
use App\Security\AuditLogger;
use App\Security\RateLimiter;
use App\Privacy\FinancialPrivacyStateService;
use App\Privacy\VaultRepository;
use App\Privacy\VaultService;
use App\Privacy\QuickUnlockRepository;
use App\Privacy\QuickUnlockService;
use App\Devices\DeviceLifecycleService;
use App\Privacy\EncryptedRecordRepository;
use App\Privacy\EncryptedRecordService;
use App\Privacy\UnlockGraceRepository;
use App\Privacy\UnlockGraceService;
use App\Controllers\UnlockGraceController;
use Throwable;

final class App
{
    private function __construct(
        private readonly Router $router,
        private readonly Config $config,
        private readonly RateLimiter $rateLimiter,
        private readonly ErrorReporter $errorReporter,
        private readonly RequestOrigin $requestOrigin,
        private readonly SecurityHeaders $securityHeaders,
        private readonly AuthService $auth,
        private readonly SessionIssuer $sessionIssuer
    ) {
    }

    /**
     * Answers the liveness (/api/v1/health) and readiness (/api/v1/ready) probes
     * without building the app. create() opens the database connection, and
     * /health must never touch the database; /ready reports a database outage
     * as JSON 503 instead of failing during app construction.
     * Returns null for every other request.
     */
    public static function probe(Request $request): ?Response
    {
        if ($request->method !== 'GET') {
            return null;
        }

        $check = match ($request->path) {
            '/api/v1/health' => 'health',
            '/api/v1/ready' => 'ready',
            default => null,
        };
        if ($check === null) {
            return null;
        }

        $config = Config::load(dirname(__DIR__, 2));
        $health = new HealthController(new StructuredLogger($config));
        $response = $check === 'health'
            ? $health->liveness()
            : $health->readiness(static function () use ($config): void {
                $pdo = Connection::make($config);
                if ($pdo->query('SELECT 1') === false) {
                    throw new \RuntimeException('Database readiness query failed');
                }
            });

        return (new SecurityHeaders(new RequestOrigin($config)))->apply($request, $response);
    }

    /**
     * Entry point for every HTTP request: health probes first, then the app.
     * Only building the app is guarded here; handle() catches its own errors.
     */
    public static function serve(Request $request): Response
    {
        self::reportProxyTrust($request);

        $probe = self::probe($request);
        if ($probe !== null) {
            return $probe;
        }

        try {
            $app = self::create();
        } catch (Throwable $e) {
            return self::startupFailure($request, $e);
        }

        return $app->handle($request);
    }

    /**
     * Logs (throttled) when the frontend proxy presents a secret that fails
     * verification. Runs before probes too, so the production monitor's calls
     * through the frontend surface a mismatch within minutes. Requests without
     * the header skip this entirely; a failure here never affects the response.
     */
    private static function reportProxyTrust(Request $request): void
    {
        if (($request->header(RequestOrigin::SECRET_HEADER) ?? '') === '') {
            return;
        }

        try {
            ProxyTrustMonitor::fromConfig(Config::load(dirname(__DIR__, 2)))->check($request);
        } catch (Throwable) {
            // Monitoring must never break request handling.
        }
    }

    public static function create(): self
    {
        $root = dirname(__DIR__, 2);
        $config = Config::load($root);
        $pdo = Connection::make($config);

        $auth = new AuthService($pdo, $config);
        $mailer = new Mailer($config);
        $rateLimiter = new RateLimiter($config);
        $structuredLogger = new StructuredLogger($config);
        $errorReporter = new ErrorReporter($config, $structuredLogger);
        $requestOrigin = new RequestOrigin($config);
        $auditLogger = new AuditLogger($pdo, $requestOrigin);
        $googleTokenVerifier = new GoogleTokenVerifier($config, $structuredLogger);
        $authIdentities = new AuthIdentityRepository($pdo);
        $passwordCredentials = new PasswordCredentialRepository($pdo);
        $authMethods = new AuthMethodService($pdo, $authIdentities, $passwordCredentials, $structuredLogger);
        $invitations = new InvitationRepository($pdo);
        $sessionIssuer = new SessionIssuer($pdo, $config);
        $invitationController = new InvitationController($pdo, $auth, $googleTokenVerifier, $mailer, $config, $auditLogger, $authIdentities, $passwordCredentials, $invitations, $sessionIssuer);
        $recentAuth = new \App\Privacy\RecentAuthGuard($config);
        $webAuthnRelyingParty = new WebAuthnRelyingParty($config);
        $passkeyService = new PasskeyService($pdo, $config, new PasskeyRepository($pdo), $webAuthnRelyingParty, $recentAuth, $sessionIssuer, $auditLogger);
        $passkeyController = new PasskeyController($auth, $passkeyService);
        $sessionController = new SessionController($pdo, $auth, $googleTokenVerifier, $auditLogger, $authIdentities, $passwordCredentials, $invitations, $sessionIssuer, $passkeyService);
        $passwordResetController = new PasswordResetController($pdo, $mailer, $config, $auditLogger, $passwordCredentials);
        $auditLogController = new AuditLogController($pdo, $auth);
        $profileController = new ProfileController($pdo, $auth, $googleTokenVerifier, $mailer, $config, $auditLogger, $authIdentities, $passwordCredentials, $authMethods, $recentAuth);
        $financialStates = new FinancialPrivacyStateService($pdo);
        $vaultRepository = new VaultRepository($pdo);
        $privacyStatusController = new PrivacyStatusController($auth, $financialStates);
        $unlockGraceRepository = new UnlockGraceRepository($pdo);
        $vaultController = new VaultController($auth, new VaultService($pdo, $vaultRepository, $financialStates, $recentAuth, $auditLogger, $unlockGraceRepository));
        $unlockGraceController = new UnlockGraceController($auth, new UnlockGraceService($config, $financialStates, $vaultRepository, $unlockGraceRepository, $auditLogger));
        $quickUnlockController = new QuickUnlockController($auth, new QuickUnlockService($pdo, $config, $financialStates, $vaultRepository, $recentAuth, new QuickUnlockRepository($pdo), $auditLogger, $webAuthnRelyingParty));
        $deviceLifecycle = new DeviceLifecycleService($pdo, new QuickUnlockRepository($pdo), $auditLogger, $unlockGraceRepository);
        $deviceController = new \App\Controllers\DeviceController($pdo, $auth, $recentAuth, $deviceLifecycle);
        $encryptedRecordController = new EncryptedRecordController($auth, new EncryptedRecordService($pdo, new EncryptedRecordRepository($pdo), new VaultRepository($pdo), $financialStates, $auditLogger));

        $router = new Router();

        $add = static function (string $method, string $path, callable $handler) use ($router): void {
            // The API exists only under /api/v1; unprefixed paths are not routes (404).
            $router->add($method, '/api/v1' . $path, $handler);
        };

        $add('GET', '/auth/invitations', fn(Request $request) => $invitationController->list($request));
        $add('POST', '/auth/invitations', fn(Request $request) => $invitationController->create($request));
        $add('DELETE', '/auth/invitations/{invite_id}', fn(Request $request, array $params) => $invitationController->revoke($request, $params));
        $add('DELETE', '/auth/invitations/{invite_id}/account', fn(Request $request, array $params) => $invitationController->deleteAccount($request, $params));
        $add('GET', '/auth/invitations/preview', fn(Request $request) => $invitationController->preview($request));
        $add('POST', '/auth/invitations/accept-password', fn(Request $request) => $invitationController->acceptPassword($request));
        $add('POST', '/auth/invitations/accept-google', fn(Request $request) => $invitationController->acceptGoogle($request));
        $add('POST', '/auth/sessions/password', fn(Request $request) => $sessionController->passwordSignIn($request));
        $add('POST', '/auth/sessions/google', fn(Request $request) => $sessionController->googleSignIn($request));
        $add('POST', '/auth/passkeys/options', fn(Request $request) => $passkeyController->signInOptions($request));
        $add('POST', '/auth/sessions/passkey', fn(Request $request) => $passkeyController->signIn($request));
        $add('POST', '/auth/sessions/reauth', fn(Request $request) => $sessionController->reauthenticate($request));
        $add('GET', '/auth/sessions/current', fn(Request $request) => $sessionController->refreshCsrf($request));
        $add('DELETE', '/auth/sessions/current', fn(Request $request) => $sessionController->signOut($request));
        $add('POST', '/auth/password-reset/request', fn(Request $request) => $passwordResetController->request($request));
        $add('POST', '/auth/password-reset/confirm', fn(Request $request) => $passwordResetController->confirm($request));

        $add('GET', '/me', fn(Request $request) => $profileController->getMe($request));
        $add('GET', '/me/auth-methods', fn(Request $request) => $profileController->getAuthMethods($request));
        $add('POST', '/me/auth-methods/google', fn(Request $request) => $profileController->connectGoogle($request));
        $add('DELETE', '/me/auth-methods/google', fn(Request $request) => $profileController->removeGoogle($request));
        $add('POST', '/me/auth-methods/password', fn(Request $request) => $profileController->addPassword($request));
        $add('PATCH', '/me/auth-methods/password', fn(Request $request) => $profileController->changePassword($request));
        $add('DELETE', '/me/auth-methods/password', fn(Request $request) => $profileController->removePassword($request));
        $add('GET', '/me/passkeys', fn(Request $request) => $passkeyController->list($request));
        $add('POST', '/me/passkeys/registration/options', fn(Request $request) => $passkeyController->registrationOptions($request));
        $add('POST', '/me/passkeys/registration/complete', fn(Request $request) => $passkeyController->registrationComplete($request));
        $add('POST', '/me/passkeys/reauth/options', fn(Request $request) => $passkeyController->reauthOptions($request));
        $add('DELETE', '/me/passkeys/{passkey_id}', fn(Request $request, array $params) => $passkeyController->delete($request, $params));
        $add('GET', '/me/privacy', $privacyStatusController);
        $add('GET', '/me/vault', fn(Request $request) => $vaultController->get($request));
        $add('POST', '/me/vault', fn(Request $request) => $vaultController->initialize($request));
        $add('PUT', '/me/vault/passphrase', fn(Request $request) => $vaultController->replacePassphrase($request));
        $add('PUT', '/me/vault/recovery', fn(Request $request) => $vaultController->replaceRecovery($request));
        $add('POST', '/me/vault/quick-unlock/registration/options', fn(Request $request) => $quickUnlockController->registrationOptions($request));
        $add('POST', '/me/vault/quick-unlock/registration/complete', fn(Request $request) => $quickUnlockController->registrationComplete($request));
        $add('POST', '/me/vault/quick-unlock/assertion/options', fn(Request $request) => $quickUnlockController->assertionOptions($request));
        $add('GET', '/me/vault/quick-unlock', fn(Request $request) => $quickUnlockController->status($request));
        $add('POST', '/me/vault/quick-unlock/assertion/complete', fn(Request $request) => $quickUnlockController->assertionComplete($request));
        $add('DELETE', '/me/vault/quick-unlock/{quick_unlock_id}', fn(Request $request, array $params) => $quickUnlockController->revoke($request, $params));
        $add('POST', '/me/vault/unlock-grace', fn(Request $request) => $unlockGraceController->create($request));
        $add('DELETE', '/me/vault/unlock-grace', fn(Request $request) => $unlockGraceController->revoke($request));
        $add('POST', '/me/vault/unlock-grace/{grace_id}/redeem', fn(Request $request, array $params) => $unlockGraceController->redeem($request, $params));
        $add('POST', '/me/vault/unlock-grace/{grace_id}/activity', fn(Request $request, array $params) => $unlockGraceController->activity($request, $params));
        $add('GET', '/me/devices', fn(Request $request) => $deviceController->list($request));
        $add('DELETE', '/me/devices/{device_id}', fn(Request $request, array $params) => $deviceController->revoke($request, $params));
        $add('POST', '/me/encrypted-records', fn(Request $request) => $encryptedRecordController->create($request));
        $add('POST', '/me/encrypted-records/batch', fn(Request $request) => $encryptedRecordController->batch($request));
        $add('GET', '/me/encrypted-records/sync', fn(Request $request) => $encryptedRecordController->sync($request));
        $add('GET', '/me/encrypted-records/{record_id}', fn(Request $request, array $params) => $encryptedRecordController->get($request, $params));
        $add('PUT', '/me/encrypted-records/{record_id}', fn(Request $request, array $params) => $encryptedRecordController->update($request, $params));
        $add('DELETE', '/me/encrypted-records/{record_id}', fn(Request $request, array $params) => $encryptedRecordController->delete($request, $params));
        $add('PATCH', '/me', fn(Request $request) => $profileController->updateMe($request));
        $add('GET', '/me/setup-status', fn(Request $request) => $profileController->getSetupStatus($request));
        $add('PATCH', '/me/onboarding-state', fn(Request $request) => $profileController->updateOnboardingState($request));
        $add('PATCH', '/me/preferences', fn(Request $request) => $profileController->updatePreferences($request));
        $add('POST', '/me/email-change/request', fn(Request $request) => $profileController->requestEmailChange($request));
        $add('POST', '/me/email-change/verify', fn(Request $request) => $profileController->verifyEmailChange($request));

        $add('GET', '/me/audit-logs', fn(Request $request) => $auditLogController->list($request));

        return new self($router, $config, $rateLimiter, $errorReporter, $requestOrigin, new SecurityHeaders($requestOrigin), $auth, $sessionIssuer);
    }

    public function handle(Request $request): Response
    {
        $requestId = $request->id();

        try {
            $this->enforceRateLimits($request);
            $response = $this->router->dispatch($request);
        } catch (HttpException $e) {
            if ($e->status >= 500) {
                $this->errorReporter->reportException($request, $e, $e->status, $requestId);
            }
            $response = Response::json([
                'error' => [
                    'code' => $e->errorCode,
                    'message' => $e->getMessage(),
                    'details' => $e->details(),
                ],
            ], $e->status);
            foreach ($e->headers as $name => $value) {
                $response = $response->withHeader($name, $value);
            }
        } catch (Throwable $e) {
            $this->errorReporter->reportException($request, $e, 500, $requestId);
            $response = self::internalErrorResponse($e, $this->config);
        }

        return $this->securityHeaders->apply($request, $this->withRenewedSessionCookie($response));
    }

    /**
     * When authentication extended a cookie session, re-send the cookie with
     * the new lifetime so the browser keeps it as long as the server does.
     * A response that already sets a cookie (sign-in, sign-out) wins.
     */
    private function withRenewedSessionCookie(Response $response): Response
    {
        $renewal = $this->auth->takeCookieRenewal();
        if ($renewal === null || isset($response->headers['Set-Cookie'])) {
            return $response;
        }

        return $response
            ->withHeader('Set-Cookie', $this->sessionIssuer->sessionCookieHeader($renewal['token'], $renewal['max_age']))
            ->withHeader('Cache-Control', 'no-store');
    }

    private function enforceRateLimits(Request $request): void
    {
        $method = strtoupper($request->method);
        $path = $this->normalizePath($request->path);
        $clientIdentifier = $this->clientIdentifier($request);

        if ($method === 'POST' && in_array($path, ['/auth/sessions/password', '/auth/sessions/google', '/auth/sessions/passkey', '/auth/sessions/reauth'], true)) {
            $max = $this->config->getInt('RATE_LIMIT_AUTH_MAX', 10);
            $window = $this->config->getInt('RATE_LIMIT_AUTH_WINDOW_SECONDS', 60);
            $this->rateLimiter->hit('auth:' . $path . ':' . $clientIdentifier, $max, $window);
            return;
        }

        if ($method === 'POST' && $path === '/auth/passkeys/options') {
            // Sign-in pages request options on load (passkey autofill), so this
            // bucket is roomier than the sign-in attempt bucket above.
            $max = $this->config->getInt('RATE_LIMIT_PASSKEY_OPTIONS_MAX', 30);
            $window = $this->config->getInt('RATE_LIMIT_PASSKEY_OPTIONS_WINDOW_SECONDS', 60);
            $this->rateLimiter->hit('passkey-options:' . $clientIdentifier, $max, $window);
            return;
        }

        if ($method === 'POST' && in_array($path, ['/auth/invitations/accept-password', '/auth/invitations/accept-google'], true)) {
            $max = $this->config->getInt('RATE_LIMIT_INVITE_ACCEPT_MAX', 10);
            $window = $this->config->getInt('RATE_LIMIT_INVITE_ACCEPT_WINDOW_SECONDS', 60);
            $this->rateLimiter->hit('invite-accept:' . $path . ':' . $clientIdentifier, $max, $window);
            return;
        }

        if ($method === 'POST' && $path === '/auth/password-reset/request') {
            $max = $this->config->getInt('RATE_LIMIT_PASSWORD_RESET_REQUEST_MAX', 5);
            $window = $this->config->getInt('RATE_LIMIT_PASSWORD_RESET_REQUEST_WINDOW_SECONDS', 600);
            $this->rateLimiter->hit('password-reset-request:' . $clientIdentifier, $max, $window);
            return;
        }

        if ($method === 'POST' && $path === '/auth/password-reset/confirm') {
            $max = $this->config->getInt('RATE_LIMIT_PASSWORD_RESET_CONFIRM_MAX', 10);
            $window = $this->config->getInt('RATE_LIMIT_PASSWORD_RESET_CONFIRM_WINDOW_SECONDS', 600);
            $this->rateLimiter->hit('password-reset-confirm:' . $clientIdentifier, $max, $window);
            return;
        }

        if ($method === 'POST' && $path === '/auth/invitations') {
            $this->hitAuthenticatedRateLimit(
                $request,
                'invite-create',
                $this->config->getInt('RATE_LIMIT_INVITE_CREATE_MAX', 10),
                $this->config->getInt('RATE_LIMIT_INVITE_CREATE_WINDOW_SECONDS', 3600)
            );
            return;
        }

        if ($method === 'DELETE' && preg_match('#^/me/devices/[^/]+$#', $path) === 1) {
            $this->hitAuthenticatedRateLimit($request, 'device-removal', $this->config->getInt('RATE_LIMIT_DEVICE_REMOVAL_MAX', 10), $this->config->getInt('RATE_LIMIT_DEVICE_REMOVAL_WINDOW_SECONDS', 600));
            return;
        }

        if ($method === 'PATCH' && in_array($path, ['/me', '/me/preferences', '/me/onboarding-state'], true)) {
            $this->hitAuthenticatedRateLimit(
                $request,
                'profile-change',
                $this->config->getInt('RATE_LIMIT_PROFILE_CHANGE_MAX', 30),
                $this->config->getInt('RATE_LIMIT_PROFILE_CHANGE_WINDOW_SECONDS', 3600)
            );
            return;
        }

        if ($method === 'POST' && $path === '/me/email-change/request') {
            $max = $this->config->getInt('RATE_LIMIT_EMAIL_CHANGE_REQUEST_MAX', 5);
            $window = $this->config->getInt('RATE_LIMIT_EMAIL_CHANGE_REQUEST_WINDOW_SECONDS', 600);
            $this->hitAuthenticatedRateLimit($request, 'email-change-request', $max, $window);
            return;
        }

        if ($method === 'POST' && $path === '/me/email-change/verify') {
            $max = $this->config->getInt('RATE_LIMIT_EMAIL_CHANGE_VERIFY_MAX', 10);
            $window = $this->config->getInt('RATE_LIMIT_EMAIL_CHANGE_VERIFY_WINDOW_SECONDS', 600);
            $this->hitAuthenticatedRateLimit($request, 'email-change-verify', $max, $window);
            return;
        }

        if ($method === 'POST' && ($path === '/me/vault/unlock-grace' || preg_match('#^/me/vault/unlock-grace/[^/]+/redeem$#', $path) === 1)) {
            $this->hitAuthenticatedRateLimit(
                $request,
                'unlock-grace',
                $this->config->getInt('RATE_LIMIT_UNLOCK_GRACE_MAX', 30),
                $this->config->getInt('RATE_LIMIT_UNLOCK_GRACE_WINDOW_SECONDS', 600)
            );
            return;
        }

        if (($method === 'POST' && preg_match('#^/me/passkeys/(registration/options|registration/complete|reauth/options)$#', $path) === 1)
            || ($method === 'DELETE' && preg_match('#^/me/passkeys/[^/]+$#', $path) === 1)) {
            $this->hitAuthenticatedRateLimit(
                $request,
                'passkey-change',
                $this->config->getInt('RATE_LIMIT_PASSKEY_CHANGE_MAX', 20),
                $this->config->getInt('RATE_LIMIT_PASSKEY_CHANGE_WINDOW_SECONDS', 600)
            );
            return;
        }

        if (preg_match('#^/me/auth-methods/(google|password)$#', $path) === 1 && in_array($method, ['POST', 'PATCH', 'DELETE'], true)) {
            $this->hitAuthenticatedRateLimit(
                $request,
                'auth-method-mutation',
                $this->config->getInt('RATE_LIMIT_AUTH_CONVERT_MAX', 5),
                $this->config->getInt('RATE_LIMIT_AUTH_CONVERT_WINDOW_SECONDS', 600)
            );
            return;
        }

        if (($method === 'GET' && $path === '/me/vault/quick-unlock')
            || ($method === 'POST' && preg_match('#^/me/vault/quick-unlock/(registration|assertion)/(options|complete)$#', $path) === 1)
            || ($method === 'DELETE' && preg_match('#^/me/vault/quick-unlock/[^/]+$#', $path) === 1)) {
            $this->hitAuthenticatedRateLimit(
                $request,
                'quick-unlock',
                $this->config->getInt('RATE_LIMIT_QUICK_UNLOCK_MAX', 20),
                $this->config->getInt('RATE_LIMIT_QUICK_UNLOCK_WINDOW_SECONDS', 600)
            );
            return;
        }
    }

    private function hitAuthenticatedRateLimit(Request $request, string $bucket, int $max, int $windowSeconds): void
    {
        $actorIdentifier = $this->requestCredentialIdentifier($request);
        $clientIdentifier = $this->clientIdentifier($request);

        $this->rateLimiter->hit($bucket . ':actor:' . $actorIdentifier, $max, $windowSeconds);
        $this->rateLimiter->hit($bucket . ':client:' . $clientIdentifier, max($max * 5, $max), $windowSeconds);
    }

    private function requestCredentialIdentifier(Request $request): string
    {
        $authHeader = (string) ($request->header('Authorization') ?? '');
        if (str_starts_with($authHeader, 'Session ')) {
            $sessionId = $this->sessionIdFromToken(trim(substr($authHeader, 8)));
            if ($sessionId !== null) {
                return 'session:' . hash('sha256', $sessionId);
            }
        }

        $cookieToken = (string) ($request->cookies['sid'] ?? '');
        if ($cookieToken !== '') {
            $sessionId = $this->sessionIdFromToken($cookieToken);
            if ($sessionId !== null) {
                return 'session:' . hash('sha256', $sessionId);
            }
        }

        return 'client:' . $this->clientIdentifier($request);
    }

    private function sessionIdFromToken(string $token): ?string
    {
        $parts = explode('.', $token, 2);
        if (count($parts) !== 2 || trim($parts[0]) === '') {
            return null;
        }

        return trim($parts[0]);
    }

    private function normalizePath(string $path): string
    {
        if (str_starts_with($path, '/api/v1')) {
            $trimmed = substr($path, strlen('/api/v1'));
            return $trimmed !== '' ? $trimmed : '/';
        }

        return $path;
    }

    private function clientIdentifier(Request $request): string
    {
        return $this->requestOrigin->clientIp($request);
    }

    private static function debugModeEnabled(Config $config): bool
    {
        $env = strtolower(trim((string) $config->get('APP_ENV', 'local')));
        if ($env === 'production') {
            return false;
        }

        return $config->getBool('APP_DEBUG', false);
    }

    /** The generic 500 envelope for unexpected failures; never exposes details in production. */
    private static function internalErrorResponse(Throwable $e, Config $config): Response
    {
        $body = [
            'error' => [
                'code' => 'INTERNAL_ERROR',
                'message' => 'Internal server error',
                'details' => [],
            ],
        ];

        if (self::debugModeEnabled($config)) {
            $body['error']['debug'] = [
                'type' => $e::class,
            ];
        }

        return Response::json($body, 500);
    }

    /**
     * The app could not be built (most often: the database is unreachable).
     * Answer with the same JSON 500 as handle() and log it, but send no webhook:
     * during an outage every request lands here, and the /ready monitor alerts once.
     */
    private static function startupFailure(Request $request, Throwable $e): Response
    {
        try {
            $config = Config::load(dirname(__DIR__, 2));
            (new ErrorReporter($config, new StructuredLogger($config)))->logException($request, $e, 500, $request->id());

            return (new SecurityHeaders(new RequestOrigin($config)))->apply($request, self::internalErrorResponse($e, $config));
        } catch (Throwable) {
            // Last resort with no dependencies: still JSON, never PHP's error page.
            return Response::json([
                'error' => [
                    'code' => 'INTERNAL_ERROR',
                    'message' => 'Internal server error',
                    'details' => [],
                ],
            ], 500);
        }
    }
}
