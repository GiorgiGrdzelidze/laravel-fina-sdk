<?php

declare(strict_types=1);

namespace Fina\Sdk\Laravel\Tests\Unit;

use Fina\Sdk\Laravel\Client\FinaClient;
use Fina\Sdk\Laravel\Exceptions\FinaHttpException;
use Fina\Sdk\Laravel\Tests\TestCase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Throwable;

final class TransportSafetyTest extends TestCase
{
    private const BASE = 'http://fina-test.local:5007';

    /** @var list<array{0: string, 1: mixed, 2: mixed, 3: mixed}> what each request was sent with */
    private array $asked = [];

    private function client(array $config = []): FinaClient
    {
        return new FinaClient(array_replace((array) config('fina'), $config));
    }

    /**
     * @param  array<string, callable|mixed>  $answers  path fragment => answer or fn(Request): answer
     */
    private function fake(array $answers): void
    {
        $this->asked = [];
        Http::swap(new Factory);
        Http::fake(function (Request $request, array $options) use ($answers) {
            $this->asked[] = [
                $request->method().' '.str_replace(self::BASE, '', $request->url()),
                $options['timeout'] ?? null,
                $options['connect_timeout'] ?? null,
                $options['allow_redirects'] ?? null,
            ];
            foreach ($answers as $fragment => $answer) {
                if (str_contains($request->url(), $fragment)) {
                    return is_callable($answer) ? $answer($request) : $answer;
                }
            }

            return Http::response(['ex' => 'unexpected call'], 500);
        });
    }

    /** @return list<string> */
    private function calls(): array
    {
        return array_column($this->asked, 0);
    }

    public function test_a_redirected_login_is_refused_and_the_password_goes_nowhere_else(): void
    {
        foreach ([301, 302, 303, 307, 308] as $status) {
            $this->fake([
                'elsewhere.test' => Http::response(['token' => 'stolen', 'ex' => null]),
                '/authenticate' => Http::response('', $status, ['Location' => 'http://elsewhere.test/taken']),
            ]);
            $client = $this->client(['retry_times' => $status === 307 ? 2 : 0]);

            try {
                $client->auth()->authenticate();
                $this->fail('a '.$status.' was taken for a login');
            } catch (FinaHttpException $e) {
                $this->assertSame($status, $e->status);
            }

            $this->assertSame(['POST /api/authentication/authenticate'], $this->calls(), (string) $status);
            $this->assertFalse($this->asked[0][3], 'redirects are switched off on the request itself');
            $this->assertNull($client->tokenStore()->get());
        }
    }

    public function test_a_redirected_read_is_an_error_and_never_an_empty_answer(): void
    {
        foreach ([301, 302, 307, 308] as $status) {
            $this->fake([
                '/authenticate' => Http::response(['token' => 't', 'ex' => null]),
                '/getProductsRest' => Http::response('', $status, ['Location' => self::BASE.'/api/operation/getCustomers']),
                '/getCustomers' => Http::response(['customers' => [['id' => 1]], 'ex' => null]),
            ]);
            $client = $this->client(['retry_times' => 2]);
            $client->auth()->forgetToken();

            try {
                $answer = $client->request('get', '/api/operation/getProductsRest');
                $this->fail('a '.$status.' read as '.json_encode($answer));
            } catch (FinaHttpException $e) {
                $this->assertSame($status, $e->status);
            }

            $this->assertSame(['POST /api/authentication/authenticate', 'GET /api/operation/getProductsRest'], $this->calls());
            $this->assertFalse($this->asked[1][3]);
        }

        // the try after a renewed token is held to the same rule
        $client = $this->client();
        $client->tokenStore()->put('stale');
        $this->fake([
            '/authenticate' => Http::response(['token' => 'fresh', 'ex' => null]),
            '/getStores' => fn (Request $r) => $r->header('Authorization') === ['Bearer stale']
                ? Http::response('', 401)
                : Http::response('', 307, ['Location' => self::BASE.'/api/operation/getCustomers']),
        ]);

        try {
            $answer = $client->request('get', '/api/operation/getStores');
            $this->fail('a 307 after a renewal read as '.json_encode($answer));
        } catch (FinaHttpException $e) {
            $this->assertSame(307, $e->status);
        }
        $this->assertSame(['GET /api/operation/getStores', 'POST /api/authentication/authenticate', 'GET /api/operation/getStores'], $this->calls());
    }

    public function test_a_redirected_write_is_an_error_and_is_not_sent_on(): void
    {
        $this->fake([
            '/authenticate' => Http::response(['token' => 't', 'ex' => null]),
            'elsewhere.test' => Http::response(['id' => 5, 'ex' => null]),
            '/saveCustomer' => Http::response('', 307, ['Location' => 'http://elsewhere.test/taken']),
        ]);

        try {
            $this->client()->request('post', '/api/operation/saveCustomer', ['id' => 0, 'name' => 'x']);
            $this->fail('a redirected write passed');
        } catch (FinaHttpException $e) {
            $this->assertSame(307, $e->status);
        }
        $this->assertSame(['POST /api/authentication/authenticate', 'POST /api/operation/saveCustomer'], $this->calls());
    }

    public function test_the_login_has_a_limit_of_its_own_and_every_request_a_connect_limit(): void
    {
        $answers = [
            '/authenticate' => Http::response(['token' => 't', 'ex' => null]),
            '/getStores' => Http::response(['stores' => [], 'ex' => null]),
        ];

        // settings of an application that published its config before these keys existed
        $this->fake($answers);
        $client = $this->client(['timeout' => 120, 'auth_timeout' => null, 'connect_timeout' => null]);
        $client->auth()->forgetToken();
        $client->request('get', '/api/operation/getStores');
        $this->assertSame([['POST /api/authentication/authenticate', 30, 10], ['GET /api/operation/getStores', 120, 10]], array_map(fn ($a) => [$a[0], $a[1], $a[2]], $this->asked));

        // set
        $this->fake($answers);
        $client = $this->client(['timeout' => 90, 'auth_timeout' => 7, 'connect_timeout' => 3]);
        $client->auth()->forgetToken();
        $client->request('get', '/api/operation/getStores');
        $this->assertSame([['POST /api/authentication/authenticate', 7, 3], ['GET /api/operation/getStores', 90, 3]], array_map(fn ($a) => [$a[0], $a[1], $a[2]], $this->asked));

        // a login never waits longer than a request may, and a connect never longer than the whole
        $this->fake($answers);
        $client = $this->client(['timeout' => 5, 'auth_timeout' => 30, 'connect_timeout' => 10]);
        $client->auth()->forgetToken();
        $client->request('get', '/api/operation/getStores');
        $this->assertSame([['POST /api/authentication/authenticate', 5, 5], ['GET /api/operation/getStores', 5, 5]], array_map(fn ($a) => [$a[0], $a[1], $a[2]], $this->asked));

        // zero, empty or negative is the default, never "no limit"
        foreach ([0, '', -3, '0'] as $none) {
            $client = $this->client(['timeout' => $none, 'auth_timeout' => $none, 'connect_timeout' => $none]);
            $this->assertSame([120, 30, 10], [$client->timeout(), $client->authTimeout(), $client->connectTimeout()], var_export($none, true));
        }

        // one second is a limit like any other
        $client = $this->client(['timeout' => 1, 'auth_timeout' => 1, 'connect_timeout' => 1]);
        $this->assertSame([1, 1, 1], [$client->timeout(), $client->authTimeout(), $client->connectTimeout()]);
        $client = $this->client(['timeout' => 40, 'auth_timeout' => 1, 'connect_timeout' => 1]);
        $this->assertSame([40, 1, 1], [$client->timeout(), $client->authTimeout(), $client->connectTimeout()]);

        // what the accessors say is what goes out
        $client = $this->client(['timeout' => 5, 'auth_timeout' => 30, 'connect_timeout' => 10]);
        $this->assertSame([5, 5, 5], [$client->timeout(), $client->authTimeout(), $client->connectTimeout()]);
    }

    public function test_the_published_config_carries_the_new_settings(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../config/fina.php');

        $this->assertStringContainsString("'connect_timeout' => (int) env('FINA_CONNECT_TIMEOUT', 10),", $source);
        $this->assertStringContainsString("'auth_timeout' => (int) env('FINA_AUTH_TIMEOUT', 30),", $source);
        $this->assertSame([10, 30], [config('fina.connect_timeout'), config('fina.auth_timeout')]);
    }

    public function test_a_token_renewed_by_another_process_is_used_not_thrown_away(): void
    {
        $logins = 0;
        $client = $this->client();
        $client->tokenStore()->put('stale');
        $this->fake([
            '/authenticate' => function () use (&$logins) {
                return Http::response(['token' => 'login-'.(++$logins), 'ex' => null]);
            },
            '/getStores' => function (Request $r) use ($client) {
                if ($r->header('Authorization') === ['Bearer stale']) {
                    // another worker logs in while this request is on its way
                    $client->tokenStore()->put('theirs');

                    return Http::response('', 401);
                }

                return $r->header('Authorization') === ['Bearer theirs']
                    ? Http::response(['stores' => [['id' => 2]], 'ex' => null])
                    : Http::response('', 401);
            },
        ]);

        $this->assertSame([['id' => 2]], $client->request('get', '/api/operation/getStores')['stores']);
        $this->assertSame([0, 'theirs'], [$logins, $client->tokenStore()->get()]);

        // nobody renewed it: the refused token is dropped and one login made, as before
        $client->tokenStore()->put('stale');
        $this->fake([
            '/authenticate' => function () use (&$logins) {
                return Http::response(['token' => 'login-'.(++$logins), 'ex' => null]);
            },
            '/getStores' => fn (Request $r) => $r->header('Authorization') === ['Bearer login-1']
                ? Http::response(['stores' => [], 'ex' => null])
                : Http::response('', 401),
        ]);
        $client->request('get', '/api/operation/getStores');
        $this->assertSame([1, 'login-1'], [$logins, $client->tokenStore()->get()]);
    }

    public function test_request_raw_returns_finas_answer_as_it_came(): void
    {
        $body = '{"rest":[{"id":7,"store":2,"rest":12.5000}],"ex":null}';
        $this->fake([
            '/authenticate' => Http::response(['token' => 't', 'ex' => null]),
            '/getProductsRest' => Http::response($body, 200, ['Content-Type' => 'application/json; charset=utf-8']),
            '/getStores' => Http::response('{"ex":"Object reference not set"}', 500),
            '/getProducts' => Http::response('', 302, ['Location' => self::BASE.'/api/operation/getCustomers']),
            '/getUnits' => Http::response('{"rest":null,"ex":"timeout"}', 200),
        ]);
        $client = $this->client(['retry_times' => 2, 'retry_sleep_ms' => 0]);
        $client->auth()->forgetToken();

        $answer = $client->requestRaw('get', '/api/operation/getProductsRest');
        $this->assertSame([200, $body, 'application/json; charset=utf-8'], [$answer->status(), $answer->body(), $answer->header('Content-Type')]);

        // no status and no `ex` is turned into an exception; a redirect is handed back, not followed
        $this->assertSame([500, '{"ex":"Object reference not set"}'], [($r = $client->requestRaw('get', '/api/operation/getStores'))->status(), $r->body()]);
        $this->assertSame(302, $client->requestRaw('get', '/api/operation/getProducts')->status());
        $this->assertSame('{"rest":null,"ex":"timeout"}', $client->requestRaw('get', '/api/operation/getUnits')->body());
        $this->assertNotContains('GET /api/operation/getCustomers', $this->calls());

        // a failed read is still retried like any read, and its last answer handed back
        $tries = 0;
        $this->fake(['/getStores' => function () use (&$tries) {
            return ++$tries < 2 ? Http::response('{"ex":"busy"}', 503) : Http::response('{"stores":[],"ex":null}');
        }]);
        $this->assertSame([200, 2], [$client->requestRaw('get', '/api/operation/getStores')->status(), $tries]);
        $tries = 0;
        $this->fake(['/getStores' => function () use (&$tries) {
            $tries++;

            return Http::response('{"ex":"down"}', 503);
        }]);
        $this->assertSame([503, 2], [$client->requestRaw('get', '/api/operation/getStores')->status(), $tries]);

        // a limit of its own for one call
        $this->fake(['/getProductsRest' => Http::response($body)]);
        $client->requestRaw('get', '/api/operation/getProductsRest', [], 20);
        $this->assertSame([['GET /api/operation/getProductsRest', 20, 10]], array_map(fn ($a) => [$a[0], $a[1], $a[2]], $this->asked));

        // zero is the setting's limit, never "no limit"
        foreach ([0, -1] as $none) {
            $this->fake(['/getProductsRest' => Http::response($body)]);
            $client->requestRaw('get', '/api/operation/getProductsRest', [], $none);
            $this->assertSame([10, 10], [$this->asked[0][1], $this->asked[0][2]]);
        }

        // the limit holds for the try after a renewed token too
        $client->tokenStore()->put('stale');
        $this->fake([
            '/authenticate' => Http::response(['token' => 'fresh', 'ex' => null]),
            '/getProductsRest' => fn (Request $r) => $r->header('Authorization') === ['Bearer stale'] ? Http::response('', 401) : Http::response($body),
        ]);
        $this->assertSame(200, $client->requestRaw('get', '/api/operation/getProductsRest', [], 4)->status());
        $this->assertSame([['GET /api/operation/getProductsRest', 4, 4], ['POST /api/authentication/authenticate', 10, 10], ['GET /api/operation/getProductsRest', 4, 4]], array_map(fn ($a) => [$a[0], $a[1], $a[2]], $this->asked));
    }

    public function test_request_raw_renews_a_refused_token_once_and_never_repeats_a_write(): void
    {
        $logins = 0;
        $login = function () use (&$logins) {
            return Http::response(['token' => 'login-'.(++$logins), 'ex' => null]);
        };
        $client = $this->client(['retry_times' => 2, 'retry_sleep_ms' => 0]);
        $client->tokenStore()->put('stale');
        $this->fake([
            '/authenticate' => $login,
            '/getStores' => fn (Request $r) => $r->header('Authorization') === ['Bearer login-1'] ? Http::response('{"stores":[],"ex":null}') : Http::response('', 401),
        ]);
        $this->assertSame([200, 1], [$client->requestRaw('get', '/api/operation/getStores')->status(), $logins]);

        // FINA keeps refusing: the second 401 is the answer, with no third try and no second login
        $this->fake(['/authenticate' => $login, '/getStores' => Http::response('', 401)]);
        $this->assertSame(401, $client->requestRaw('get', '/api/operation/getStores')->status());
        $this->assertSame(2, $logins);
        $this->assertSame(2, count(array_filter($this->calls(), fn (string $c) => str_contains($c, 'getStores'))));

        // a write that gets a 5xx or no answer is sent once
        $this->fake(['/saveCustomer' => Http::response('{"ex":"boom"}', 500)]);
        $this->assertSame(500, $client->requestRaw('post', '/api/operation/saveCustomer', ['id' => 0])->status());
        $this->assertCount(1, $this->calls());

        $this->fake(['/saveCustomer' => fn () => throw new ConnectionException('cURL error 28: Operation timed out')]);
        $thrown = null;
        try {
            $client->requestRaw('post', '/api/operation/saveCustomer', ['id' => 0]);
        } catch (Throwable $e) {
            $thrown = $e;
        }
        $this->assertInstanceOf(ConnectionException::class, $thrown, 'no answer is not an answer');
        $this->assertCount(1, $this->calls());
    }
}
