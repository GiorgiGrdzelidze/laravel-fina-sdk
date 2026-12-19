<?php

declare(strict_types=1);

/**
 * HTTP client wrapper for the FINA Web API with auth retry and consistent error handling.
 */

namespace Fina\Sdk\Laravel\Client;

use Fina\Sdk\Laravel\Auth\AuthService;
use Fina\Sdk\Laravel\Auth\TokenStore;
use Fina\Sdk\Laravel\Exceptions\FinaConfigException;
use Fina\Sdk\Laravel\Exceptions\FinaHttpException;
use Fina\Sdk\Laravel\Exceptions\FinaRemoteException;
use Fina\Sdk\Laravel\FinaSdkServiceProvider;
use Fina\Sdk\Laravel\Operation\CustomersApi;
use Fina\Sdk\Laravel\Operation\DocumentsApi;
use Fina\Sdk\Laravel\Operation\InventoriesApi;
use Fina\Sdk\Laravel\Operation\LoyaltyApi;
use Fina\Sdk\Laravel\Operation\ProductsApi;
use Fina\Sdk\Laravel\Operation\ReferenceApi;
use Fina\Sdk\Laravel\Operation\ServicesApi;
use Fina\Sdk\Laravel\Operation\VendorsApi;
use Fina\Sdk\Laravel\Reporting\JournalsApi;
use Fina\Sdk\Laravel\Reporting\ReportingApi;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Central client for the FINA Web API.
 *
 * Manages configuration, authentication, HTTP transport, and provides
 * lazy-loaded accessors for all API modules (Operation + Reporting).
 *
 * Resolve via `app(FinaClient::class)` or `app('fina')`.
 *
 * @see FinaSdkServiceProvider
 */
final class FinaClient
{
    private array $config;

    private TokenStore $tokenStore;

    private AuthService $auth;

    private ?CustomersApi $customersApi = null;

    private ?VendorsApi $vendorsApi = null;

    private ?ProductsApi $productsApi = null;

    private ?DocumentsApi $documentsApi = null;

    private ?LoyaltyApi $loyaltyApi = null;

    private ?ReferenceApi $referenceApi = null;

    private ?ServicesApi $servicesApi = null;

    private ?InventoriesApi $inventoriesApi = null;

    private ?JournalsApi $journalsApi = null;

    private ?ReportingApi $reportingApi = null;

    /**
     * @param  array<string, mixed>  $config  Merged FINA SDK configuration (from config/fina.php).
     *
     * @throws FinaConfigException If required config values are missing, or the tenant key holds a control character.
     */
    public function __construct(array $config)
    {
        $this->config = $config;

        $baseUrl = rtrim((string) ($this->config['base_url'] ?? ''), '/');
        if ($baseUrl === '') {
            throw new FinaConfigException('FINA base_url is missing. Set FINA_BASE_URL in .env or config/fina.php');
        }

        $login = (string) ($this->config['login'] ?? '');
        $password = (string) ($this->config['password'] ?? '');
        if ($login === '' || $password === '') {
            throw new FinaConfigException('FINA credentials are missing. Set FINA_LOGIN and FINA_PASSWORD.');
        }

        // it goes out as a header; the message never repeats it
        if (preg_match('/[\x00-\x1F\x7F]/', (string) ($this->config['tenant_key'] ?? '')) === 1) {
            throw new FinaConfigException('FINA tenant_key contains a control character. Check FINA_TENANT_KEY.');
        }

        // a tenant gets its own token; without one the key is what it always was
        $tenantKey = $this->tenantKey();

        $cacheKey = ($this->config['token_cache_key_prefix'] ?? 'fina:sdk:token:')
            .sha1($baseUrl.'|'.$login.($tenantKey !== null ? '|'.$tenantKey : ''));

        $ttl = (int) ($this->config['token_cache_ttl_seconds'] ?? (35 * 3600));

        $this->tokenStore = new TokenStore($cacheKey, $ttl);
        $this->auth = new AuthService($this);
    }

    /**
     * Get the configured FINA base URL (without trailing slash).
     */
    public function baseUrl(): string
    {
        return rtrim((string) $this->config['base_url'], '/');
    }

    /**
     * Get the configured FINA login.
     */
    public function login(): string
    {
        return (string) $this->config['login'];
    }

    /**
     * Get the configured FINA password.
     */
    public function password(): string
    {
        return (string) $this->config['password'];
    }

    /**
     * Get the MultiTenant key sent as the `tenant_key` header, or null when none is configured.
     */
    public function tenantKey(): ?string
    {
        $key = trim((string) ($this->config['tenant_key'] ?? ''));

        return $key !== '' ? $key : null;
    }

    /**
     * Get all configured API prefixes.
     *
     * @return array<string, string>
     */
    public function prefixes(): array
    {
        return (array) ($this->config['prefixes'] ?? []);
    }

    /**
     * Returns prefix path without trailing slash, e.g. '/api/operation'
     */
    public function prefix(string $key): string
    {
        $prefix = (string) ($this->prefixes()[$key] ?? '');

        return $prefix !== '' ? rtrim($prefix, '/') : '';
    }

    /**
     * Seconds a request may take: `timeout`, or 120 when it is missing or below 1.
     */
    public function timeout(): int
    {
        $timeout = (int) ($this->config['timeout'] ?? 0);

        return $timeout >= 1 ? $timeout : 120;
    }

    /**
     * Seconds to wait for FINA to accept the connection: `connect_timeout`, or 10 when it is missing or below 1,
     * and never longer than `timeout`.
     */
    public function connectTimeout(): int
    {
        $timeout = (int) ($this->config['connect_timeout'] ?? 0);

        return min($timeout >= 1 ? $timeout : 10, $this->timeout());
    }

    /**
     * Seconds one try of authenticate may take: `auth_timeout`, or 30 when it is missing or below 1, and never
     * longer than `timeout`. A login is one short answer; it does not get the patience of a report.
     */
    public function authTimeout(): int
    {
        $timeout = (int) ($this->config['auth_timeout'] ?? 0);

        return min($timeout >= 1 ? $timeout : 30, $this->timeout());
    }

    /**
     * Create a pre-configured HTTP client instance. It never follows a redirect: a 3xx comes back as the answer,
     * so a request's body, the tenant key or a login's password is not sent on to wherever the answer points.
     *
     * @param  string|null  $token  Optional bearer token to attach.
     * @param  int|null  $timeout  Seconds this request may take; null uses `timeout`.
     * @param  bool  $throw  False: after the last retry a failed answer is returned instead of thrown, and a 401 is
     *                       not retried at all (a new login answers it, not a repeat).
     */
    public function http(?string $token = null, bool $retry = true, ?int $timeout = null, bool $throw = true): PendingRequest
    {
        $timeout = $timeout !== null && $timeout >= 1 ? $timeout : $this->timeout();
        $retryTimes = (int) ($this->config['retry_times'] ?? 2);
        $retrySleepMs = (int) ($this->config['retry_sleep_ms'] ?? 300);

        $req = Http::acceptJson()
            ->asJson()
            ->timeout($timeout)
            ->connectTimeout(min($this->connectTimeout(), $timeout))
            ->withoutRedirecting()
            ->baseUrl($this->baseUrl());

        if ($retry && $retryTimes > 0) {
            $req = $throw
                ? $req->retry($retryTimes, $retrySleepMs)
                : $req->retry($retryTimes, $retrySleepMs, fn (?Throwable $e): bool => $e !== null && ! ($e instanceof RequestException && $e->response->status() === 401), throw: false);
        }

        if ($token) {
            $req = $req->withToken($token);
        }

        $tenantKey = $this->tenantKey();
        if ($tenantKey !== null) {
            $req = $req->withHeaders(['tenant_key' => $tenantKey]);
        }

        return $req;
    }

    /**
     * Get the token store instance.
     */
    public function tokenStore(): TokenStore
    {
        return $this->tokenStore;
    }

    /**
     * Get the authentication service instance.
     */
    public function auth(): AuthService
    {
        return $this->auth;
    }

    /**
     * Send an authorized request with auto token refresh on 401 (retry once).
     *
     * @param  'get'|'post'|'put'|'patch'|'delete'  $method
     */
    public function request(string $method, string $url, array $data = []): array
    {
        $token = $this->auth()->token();

        try {
            $resp = $this->answered($this->send($method, $url, $token, $data)->throw());

            return is_array($resp->json()) ? $resp->json() : [];
        } catch (RequestException $e) {
            $status = $e->response?->status() ?? 0;

            if ($status === 401) {
                // Refresh token and retry once
                $newToken = $this->renewedToken($token);

                try {
                    $resp = $this->answered($this->send($method, $url, $newToken, $data)->throw());

                    return is_array($resp->json()) ? $resp->json() : [];
                } catch (RequestException $e2) {
                    $status2 = $e2->response?->status() ?? 0;
                    $body2 = $e2->response?->body();

                    throw new FinaHttpException($status2, $body2, $e2);
                }
            }

            $body = $e->response?->body();

            throw new FinaHttpException($status, $body, $e);
        }
    }

    /**
     * Send an authorized request and return FINA's answer as it came: status, headers and body, nothing parsed and
     * no status turned into an exception. A 401 gets one new login and one more try, as in request(); a write is
     * sent once per try and never repeated by the transport. A redirect is returned, not followed. Only a
     * failure to get any answer throws (Illuminate's ConnectionException), or a login that fails.
     *
     * @param  'get'|'post'|'put'|'patch'|'delete'  $method
     * @param  int|null  $timeout  Seconds each try may take; null uses `timeout`.
     *
     * @throws FinaHttpException If the login fails.
     * @throws FinaRemoteException If the login is refused.
     */
    public function requestRaw(string $method, string $url, array $data = [], ?int $timeout = null): Response
    {
        $token = $this->auth()->token();
        $resp = $this->send($method, $url, $token, $data, $timeout, throw: false);

        return $resp->status() === 401
            ? $this->send($method, $url, $this->renewedToken($token), $data, $timeout, throw: false)
            : $resp;
    }

    /**
     * A token to try again with after FINA turned `$refused` down. The kept token is dropped only while it is
     * still the refused one: another process may have logged in meanwhile, and its token is used, not thrown away.
     */
    private function renewedToken(string $refused): string
    {
        if ($this->tokenStore->get() === $refused) {
            $this->auth()->forgetToken();
        }

        return $this->auth()->token();
    }

    /**
     * A redirect is not an answer to the request: without this an unfollowed 3xx would read as an empty success.
     *
     * @throws FinaHttpException
     */
    private function answered(Response $resp): Response
    {
        if ($resp->redirect()) {
            throw new FinaHttpException($resp->status(), $resp->body());
        }

        return $resp;
    }

    /**
     * Whether a request writes to FINA (save* / update* / fulfillment*). A write is never repeated by the
     * transport: a timeout or a 5xx after FINA saved the document would create it twice.
     */
    public static function isWrite(string $method, string $url): bool
    {
        $last = strtolower((string) basename((string) parse_url($url, PHP_URL_PATH)));

        return strtolower($method) !== 'get'
            && (str_starts_with($last, 'save') || str_starts_with($last, 'update') || str_starts_with($last, 'fulfillment'));
    }

    private function send(string $method, string $url, string $token, array $data = [], ?int $timeout = null, bool $throw = true): Response
    {
        $req = $this->http($token, retry: ! self::isWrite($method, $url), timeout: $timeout, throw: $throw);

        return match (strtolower($method)) {
            'get' => $req->get($url, $data),
            'post' => $req->post($url, $data),
            'put' => $req->put($url, $data),
            'patch' => $req->patch($url, $data),
            'delete' => $req->delete($url, $data),
            default => $req->send($method, $url, ['json' => $data]),
        };
    }

    /** Get the Customers API client. */
    public function customers(): CustomersApi
    {
        return $this->customersApi ??= new CustomersApi($this);
    }

    /** Get the Vendors API client. */
    public function vendors(): VendorsApi
    {
        return $this->vendorsApi ??= new VendorsApi($this);
    }

    /** Get the Products API client. */
    public function products(): ProductsApi
    {
        return $this->productsApi ??= new ProductsApi($this);
    }

    /** Get the Documents API client. */
    public function documents(): DocumentsApi
    {
        return $this->documentsApi ??= new DocumentsApi($this);
    }

    /** Get the Loyalty API client. */
    public function loyalty(): LoyaltyApi
    {
        return $this->loyaltyApi ??= new LoyaltyApi($this);
    }

    /** Get the Reference data API client. */
    public function reference(): ReferenceApi
    {
        return $this->referenceApi ??= new ReferenceApi($this);
    }

    /** Get the Services catalog API client. */
    public function services(): ServicesApi
    {
        return $this->servicesApi ??= new ServicesApi($this);
    }

    /** Get the Inventories (fixed assets) API client. */
    public function inventories(): InventoriesApi
    {
        return $this->inventoriesApi ??= new InventoriesApi($this);
    }

    /** Get the Journals API client (low-level reporting). */
    public function journals(): JournalsApi
    {
        return $this->journalsApi ??= new JournalsApi($this);
    }

    /** Get the Reporting API client (preferred — includes typed + chunked methods). */
    public function reporting(): ReportingApi
    {
        return $this->reportingApi ??= new ReportingApi($this);
    }
}
