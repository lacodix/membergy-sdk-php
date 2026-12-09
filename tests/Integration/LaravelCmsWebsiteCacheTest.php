<?php

declare(strict_types=1);

namespace Lacodix\MembergySdk\Tests\Integration;

use ArrayObject;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\Repository;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use Lacodix\MembergySdk\Cache\CacheClock;
use Lacodix\MembergySdk\Cache\ResponseCache;
use Lacodix\MembergySdk\Exceptions\HttpRequestException;
use Lacodix\MembergySdk\Exceptions\TransportException;
use Lacodix\MembergySdk\Laravel\MembergyServiceProvider;
use Lacodix\MembergySdk\MembergyClient;
use Lacodix\MembergySdk\Requests\Content\ListBoilerplatesRequest;
use Lacodix\MembergySdk\Requests\Content\ListMenusRequest;
use Lacodix\MembergySdk\Requests\Content\ListPagesRequest;
use Lacodix\MembergySdk\Requests\Content\ShowBoilerplateRequest;
use Lacodix\MembergySdk\Requests\Content\ShowContactFormRequest;
use Lacodix\MembergySdk\Requests\Content\ShowMenuRequest;
use Lacodix\MembergySdk\Requests\Content\ShowPageRequest;
use Lacodix\MembergySdk\Tests\Support\MutableCacheClock;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;
use Throwable;

/** Local Laravel HTTP requests with a mocked Membergy transport. */
final class LaravelCmsWebsiteCacheTest extends TestCase
{
    /** @return list<class-string> */
    protected function getPackageProviders($app): array
    {
        return [MembergyServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('membergy.base_url', 'https://api.membergy.test');
        $app['config']->set('membergy.tenant', 'demo');
        $app['config']->set('membergy.cms_token', testCmsToken());
        $app['config']->set('membergy.cache.store', 'array');
    }

    public function test_it_obeys_the_configured_website_ttl_across_laravel_request_scopes(): void
    {
        $this->app['config']->set('membergy.cache.website_ttl', 300);
        $clock = new MutableCacheClock;
        $this->app->instance(CacheClock::class, $clock);
        /** @var ArrayObject<int, MembergyClient> $clients */
        $clients = new ArrayObject;
        $title = 'Original synthetic page';
        $mock = new MockClient([ShowPageRequest::class => static function () use (&$title): MockResponse {
            $payload = contractFixture('pages/show.json');
            $payload['data']['title'] = $title;

            return MockResponse::make($payload, headers: guestWebsiteCacheHeaders());
        }]);

        Route::get('/website', static function (MembergyClient $client) use ($mock, $clients): string {
            $clients[] = $client;
            $client->connector()->withMockClient($mock);

            return $client->content()->pages()->find('willkommen')->title;
        });

        $this->get('/website')->assertOk()->assertSeeText($title);
        $title = 'Updated synthetic page';
        $clock->advance(299);
        $this->app->forgetScopedInstances();
        $this->get('/website')->assertOk()->assertSeeText('Original synthetic page');
        $mock->assertSentCount(1);
        self::assertCount(2, $clients);
        self::assertNotSame($clients[0], $clients[1]);

        $clock->advance(1);
        $this->app->forgetScopedInstances();
        $this->get('/website')->assertOk()->assertSeeText($title);
        $mock->assertSentCount(2);
        self::assertCount(3, $clients);
        self::assertNotSame($clients[1], $clients[2]);
    }

    public function test_it_rejects_an_enabled_website_ttl_below_five_minutes(): void
    {
        $this->app['config']->set('membergy.cache.website_ttl', 299);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('at least 300 seconds');
        $this->app->make(MembergyClient::class);
    }

    public function test_older_published_cache_config_keeps_the_website_default(): void
    {
        $this->app['config']->set('membergy.cache', [
            'enabled' => true,
            'store' => 'array',
            'ttl' => 60,
            'resource_ttls' => ['pages' => 60],
        ]);
        $clock = new MutableCacheClock;
        $this->app->instance(CacheClock::class, $clock);
        $mock = new MockClient([$this->pageResponse('Guest original'), $this->pageResponse('Guest refreshed')]);

        self::assertSame('Guest original', $this->pageClient($mock)->content()->pages()->find('willkommen')->title);
        $clock->advance(899);
        self::assertSame('Guest original', $this->pageClient($mock)->content()->pages()->find('willkommen')->title);
        $mock->assertSentCount(1);
        $clock->advance(1);
        self::assertSame('Guest refreshed', $this->pageClient($mock)->content()->pages()->find('willkommen')->title);
        $mock->assertSentCount(2);
    }

    public function test_a_pages_purge_refreshes_lists_and_details_while_other_website_groups_stay_warm(): void
    {
        $revision = 'original';
        $fixtures = [
            ListPagesRequest::class => ['pages/index.json', 'title', 'Page list'],
            ShowPageRequest::class => ['pages/show.json', 'title', 'Page detail'],
            ListMenusRequest::class => ['menus/index.json', 'title', 'Menu list'],
            ShowMenuRequest::class => ['menus/show.json', 'title', 'Menu detail'],
            ListBoilerplatesRequest::class => ['boilerplates/index.json', 'content', 'Boilerplate list'],
            ShowBoilerplateRequest::class => ['boilerplates/show.json', 'content', 'Boilerplate detail'],
        ];
        $mock = new MockClient(['*' => static function (PendingRequest $pending) use (&$revision, $fixtures): MockResponse {
            [$fixture, $field, $label] = $fixtures[$pending->getRequest()::class];
            $payload = contractFixture($fixture);
            $variant = $pending->query()->get('page') ?? $pending->query()->get('include') ?? 'default';
            $marker = "{$label} {$variant} {$revision}";
            if (array_is_list($payload['data'])) {
                $payload['data'][0][$field] = $marker;
            } else {
                $payload['data'][$field] = $marker;
            }

            return MockResponse::make($payload, headers: guestWebsiteCacheHeaders());
        }]);

        Route::get('/website/{page}', static function (MembergyClient $client, string $page) use ($mock): string {
            $client->connector()->withMockClient($mock);
            $content = $client->content();

            return implode(' | ', [
                $content->pages()->page((int) $page)->get()->items[0]->title,
                $content->pages()->find('willkommen', includeDynamic: $page === '2')->title,
                $content->menus()->get()->items[0]->title,
                $content->menus()->find('main')->title,
                $content->boilerplates()->get()->items[0]->content,
                $content->boilerplates()->find('rundschreiben-anrede')->content,
            ]);
        });

        $store = $this->app['cache']->store('array');
        $store->put('host-application-key', 'host value');
        $this->visitWebsite('/website/1')->assertSeeText('Page list 1 original')->assertSeeText('Page detail default original');
        $this->visitWebsite('/website/2')->assertSeeText('Page list 2 original')->assertSeeText('Page detail dynamic original');
        $mock->assertSentCount(8);

        $revision = 'edited';
        $this->visitWebsite('/website/1')->assertSeeText('Page list 1 original');
        $this->visitWebsite('/website/2')->assertSeeText('Page list 2 original');
        $mock->assertSentCount(8);

        self::assertSame(0, Artisan::call('membergy:cache-clear', ['resource' => 'pages']));
        $this->visitWebsite('/website/1')->assertSeeText('Page list 1 edited')->assertSeeText('Page detail default edited');
        $this->visitWebsite('/website/2')->assertSeeText('Page list 2 edited')->assertSeeText('Page detail dynamic edited')
            ->assertSeeText('Menu list default original')->assertSeeText('Menu detail default original')
            ->assertSeeText('Boilerplate list default original')->assertSeeText('Boilerplate detail default original');
        $mock->assertSentCount(12);

        self::assertSame(0, Artisan::call('membergy:cache-clear'));
        $this->visitWebsite('/website/1')->assertSeeText('Menu detail default edited')->assertSeeText('Boilerplate detail default edited');
        $mock->assertSentCount(18);
        self::assertSame('host value', $store->get('host-application-key'));
    }

    public function test_website_requests_keep_tenant_cms_credential_representation_and_visitor_scope_separate(): void
    {
        $this->app['config']->set('app.key', 'base64:'.base64_encode(hash('sha256', 'synthetic-website-test-key', true)));
        $otherCmsToken = hash('sha256', 'second-synthetic-website-credential');
        $mock = new MockClient([ShowPageRequest::class => static function (PendingRequest $pending) use ($otherCmsToken): MockResponse {
            $psr = $pending->createPsrRequest();
            $member = $psr->hasHeader('Authorization');
            $title = match (true) {
                $member => 'Synthetic member view',
                str_contains($psr->getUri()->getPath(), '/tenant/second/') => 'Second tenant view',
                hash_equals($otherCmsToken, $psr->getHeaderLine('X-Membergy-Cms-Token')) => 'Rotated CMS credential view',
                $psr->getHeaderLine('Accept') === 'application/vnd.membergy.test+json' => 'Alternate representation view',
                default => 'Original guest view',
            };
            $payload = contractFixture('pages/show.json');
            $payload['data']['title'] = $title;
            $headers = $member ? ['Content-Type' => 'application/json', 'Cache-Control' => 'private, no-store'] : guestWebsiteCacheHeaders();

            return MockResponse::make($payload, headers: $headers);
        }]);

        Route::middleware('web')->get('/website/{format?}', static function (MembergyClient $client, ?string $format = null) use ($mock): string {
            $client->connector()->withMockClient($mock);
            if ($format === 'alternate') {
                $client->connector()->headers()->add('Accept', 'application/vnd.membergy.test+json');
            }

            return $client->content()->pages()->find('willkommen')->title;
        });

        $this->visitWebsite('/website')->assertSeeText('Original guest view');
        $this->visitWebsite('/website/alternate')->assertSeeText('Alternate representation view');
        $this->visitWebsite('/website/alternate')->assertSeeText('Alternate representation view');
        $mock->assertSentCount(2);

        $this->app['config']->set('membergy.cms_token', $otherCmsToken);
        $this->visitWebsite('/website')->assertSeeText('Rotated CMS credential view');
        $this->app['config']->set('membergy.tenant', 'second');
        $this->visitWebsite('/website')->assertSeeText('Second tenant view');
        $this->visitWebsite('/website')->assertSeeText('Second tenant view');
        $mock->assertSentCount(4);

        $this->app['config']->set('membergy.cms_token', testCmsToken());
        $this->app['config']->set('membergy.tenant', 'demo');
        $this->visitWebsite('/website')->assertSeeText('Original guest view');
        $mock->assertSentCount(4);

        $this->withSession(['membergy_user_token' => 'synthetic-website-visitor']);
        $this->visitWebsite('/website')->assertSeeText('Synthetic member view');
        $this->visitWebsite('/website')->assertSeeText('Synthetic member view');
        $mock->assertSentCount(6);
        $this->flushSession();
        $this->visitWebsite('/website')->assertSeeText('Original guest view');
        $mock->assertSentCount(6);
    }

    public function test_a_cached_page_still_fetches_a_fresh_interactive_form_ticket(): void
    {
        $ticket = 0;
        $formUuid = '11111111-1111-4111-8111-111111111111';
        $mock = new MockClient([
            ShowPageRequest::class => $this->pageResponse('Contact page'),
            ShowContactFormRequest::class => static function () use (&$ticket, $formUuid): MockResponse {
                return MockResponse::make(['data' => [
                    'uuid' => $formUuid,
                    'name' => 'Synthetic contact form',
                    'definition' => ['schema_version' => 1, 'fields' => [], 'messages' => ['success' => 'Sent', 'error' => 'Failed']],
                    'submission_ticket' => 'synthetic-ticket-'.++$ticket,
                    'minimum_seconds' => 3,
                    'expires_at' => '2026-12-04T12:15:00+00:00',
                ]], headers: ['Content-Type' => 'application/json', 'Cache-Control' => 'private, no-store']);
            },
        ]);
        Route::get('/website/contact', static function (MembergyClient $client) use ($mock, $formUuid) {
            $client->connector()->withMockClient($mock);
            $page = $client->content()->pages()->find('kontakt');
            $form = $client->content()->forms()->find($formUuid);

            return response($page->title.' '.$form->submissionTicket)->header('Cache-Control', 'private, no-store');
        });

        $this->visitWebsite('/website/contact')->assertSeeText('Contact page synthetic-ticket-1');
        $this->visitWebsite('/website/contact')->assertSeeText('Contact page synthetic-ticket-2');
        $mock->assertSentCount(3);
    }

    public function test_artisan_purges_while_caching_is_disabled_during_rollback(): void
    {
        $title = 'Before cache withdrawal';
        $mock = new MockClient([ShowPageRequest::class => static function () use (&$title): MockResponse {
            $payload = contractFixture('pages/show.json');
            $payload['data']['title'] = $title;

            return MockResponse::make($payload, headers: guestWebsiteCacheHeaders());
        }]);
        Route::get('/website', static function (MembergyClient $client) use ($mock): string {
            $client->connector()->withMockClient($mock);

            return $client->content()->pages()->find('willkommen')->title;
        });

        $this->get('/website')->assertOk()->assertSeeText($title);
        $title = 'After cache withdrawal';
        $this->app['config']->set('membergy.cache.enabled', false);
        $this->app->forgetScopedInstances();
        $this->get('/website')->assertOk()->assertSeeText($title);
        self::assertSame(0, Artisan::call('membergy:cache-clear', ['resource' => 'pages']));

        $this->app['config']->set('membergy.cache.enabled', true);
        $this->app->forgetScopedInstances();
        $this->get('/website')->assertOk()->assertSeeText($title);
        $mock->assertSentCount(3);
    }

    #[DataProvider('workerRefreshes')]
    public function test_independent_workers_share_one_website_refresh(bool $expired, bool $retry): void
    {
        if (! function_exists('pcntl_fork') || ! function_exists('pcntl_waitpid')) {
            self::markTestSkipped('Independent cache workers require pcntl.');
        }

        $directory = sys_get_temp_dir().'/membergy-website-'.bin2hex(random_bytes(8));
        mkdir($directory);
        $this->app['config']->set('membergy.cache.store', 'file');
        $this->app['config']->set('cache.stores.file.driver', 'membergy-observed-file');
        $this->app['config']->set('cache.stores.file.path', $directory.'/cache');
        $this->app['config']->set('cache.stores.file.lock_path', $directory.'/locks');
        $this->app['cache']->extend('membergy-observed-file', function ($app, array $config): Repository {
            $store = new ContentionObservedFileStore($app['files'], $config['path']);

            return new Repository($store->setLockDirectory($config['lock_path']));
        });
        $this->app['config']->set('membergy.transport.retry_interval', 0);
        $clock = new MutableCacheClock;
        $this->app->instance(CacheClock::class, $clock);

        $pid = null;
        try {
            if ($expired) {
                $this->pageClient(new MockClient([$this->pageResponse('Expired synthetic page')]))
                    ->content()->pages()->find('willkommen');
                $clock->advance(900);
            }

            $pid = pcntl_fork();
            if ($pid === 0) {
                try {
                    self::waitForMarker($directory.'/owner');
                    $this->app->forgetInstance(ResponseCache::class);
                    $this->app['cache']->forgetDriver('file');
                    $client = $this->pageClient(new MockClient([ShowPageRequest::class => function () use ($directory): MockResponse {
                        file_put_contents($directory.'/sends', "follower\n", FILE_APPEND | LOCK_EX);

                        return $this->pageResponse('Unexpected follower response');
                    }]));
                    file_put_contents($directory.'/result', $client->content()->pages()->find('willkommen')->title);
                    exit(0);
                } catch (Throwable $exception) {
                    file_put_contents($directory.'/result', $exception::class);
                    exit(1);
                }
            }

            self::assertGreaterThan(0, $pid);
            $client = $this->pageClient(new MockClient([ShowPageRequest::class => function () use ($directory, $retry): MockResponse {
                file_put_contents($directory.'/sends', "owner\n", FILE_APPEND | LOCK_EX);
                if (! is_file($directory.'/owner')) {
                    touch($directory.'/owner');
                    self::waitForMarker($directory.'/contended');

                    if ($retry) {
                        return MockResponse::make([], 503);
                    }
                }

                return $this->pageResponse('Shared synthetic refresh');
            }]));
            self::assertSame('Shared synthetic refresh', $client->content()->pages()->find('willkommen')->title);
            self::assertSame($pid, pcntl_waitpid($pid, $status));
            $pid = null;
            self::assertSame(0, pcntl_wexitstatus($status), (string) file_get_contents($directory.'/result'));
            self::assertSame(str_repeat("owner\n", $retry ? 2 : 1), file_get_contents($directory.'/sends'));
            self::assertSame('Shared synthetic refresh', file_get_contents($directory.'/result'));
        } finally {
            if ($pid !== null && $pid > 0) {
                pcntl_waitpid($pid, $status);
            }
            (new Filesystem)->deleteDirectory($directory);
        }
    }

    /** @return array<string, array{bool, bool}> */
    public static function workerRefreshes(): array
    {
        return [
            'cold cache with a transport retry' => [false, true],
            'expired cache' => [true, false],
        ];
    }

    #[DataProvider('failedRefreshes')]
    public function test_refresh_lock_is_released_when_the_upstream_call_fails(string $failure, string $exceptionClass): void
    {
        $this->app['config']->set('membergy.transport.tries', 1);
        $store = $this->app['cache']->store('array')->getStore();
        self::assertInstanceOf(ArrayStore::class, $store);
        $mock = new MockClient([ShowPageRequest::class => static function (PendingRequest $pending) use ($failure, $store): MockResponse {
            self::assertCount(1, $store->locks);

            return match ($failure) {
                'http' => MockResponse::make([], 503),
                'transport' => MockResponse::make()->throw(new FatalRequestException(new RuntimeException('Synthetic transport failure'), $pending)),
                default => throw new RuntimeException('Synthetic unexpected failure'),
            };
        }]);

        try {
            $this->pageClient($mock)->content()->pages()->find('willkommen');
            self::fail('Expected the upstream call to fail.');
        } catch (Throwable $exception) {
            self::assertSame($exceptionClass, $exception::class);
        }
        self::assertSame([], $store->locks);
    }

    /** @return list<array{string, class-string<Throwable>}> */
    public static function failedRefreshes(): array
    {
        return [
            ['http', HttpRequestException::class],
            ['transport', TransportException::class],
            ['unexpected', RuntimeException::class],
        ];
    }

    public function test_waiting_for_a_busy_refresh_is_bounded_and_sends_nothing(): void
    {
        $this->app['config']->set('membergy.transport.request_timeout', 0.1);
        $followerMock = new MockClient([$this->pageResponse('Unexpected duplicate fetch')]);
        $follower = $this->pageClient($followerMock);
        $owner = $this->pageClient(new MockClient([function () use ($follower): MockResponse {
            $start = hrtime(true);
            try {
                $follower->content()->pages()->find('willkommen');
                self::fail('Expected bounded contention to surface a transport failure.');
            } catch (TransportException) {
                self::assertLessThan(2.0, (hrtime(true) - $start) / 1_000_000_000);
            }

            return $this->pageResponse('Owner response');
        }]));

        self::assertSame('Owner response', $owner->content()->pages()->find('willkommen')->title);
        self::assertSame('Owner response', $follower->content()->pages()->find('willkommen')->title);
        $followerMock->assertSentCount(0);
    }

    public function test_an_uncontended_refresh_attempts_the_lock_even_with_a_subsecond_budget(): void
    {
        $this->app['config']->set('membergy.transport.request_timeout', 0.000000000001);
        $mock = new MockClient([$this->pageResponse('Uncontended synthetic page')]);

        self::assertSame('Uncontended synthetic page', $this->pageClient($mock)->content()->pages()->find('willkommen')->title);
        $mock->assertSentCount(1);
    }

    public function test_an_owner_attempts_release_even_after_the_local_lease_deadline(): void
    {
        $this->app['config']->set('membergy.transport.tries', 1);
        $this->app['config']->set('membergy.transport.connect_timeout', 0.1);
        $this->app['config']->set('membergy.transport.request_timeout', 0.1);
        $store = $this->app['cache']->store('array')->getStore();
        self::assertInstanceOf(ArrayStore::class, $store);
        $mock = new MockClient([function () use ($store): MockResponse {
            self::assertCount(1, $store->locks);
            // This mocked transport can exceed the two-second lease calculated from the configured timeout.
            usleep(2_025_000);

            return $this->pageResponse('Response after the lease deadline');
        }]);

        self::assertSame('Response after the lease deadline', $this->pageClient($mock)->content()->pages()->find('willkommen')->title);
        self::assertCount(0, $store->locks);
    }

    public function test_with_cache_accepts_a_laravel_repository_as_an_explicit_psr_store(): void
    {
        $store = $this->app['cache']->store('array');
        $mock = new MockClient([$this->pageResponse('Shared Laravel PSR-16 entry')]);
        for ($scope = 0; $scope < 2; $scope++) {
            $client = new MembergyClient('https://api.membergy.test', 'demo', cmsToken: testCmsToken());
            $client = $client->withCache($store);
            $client->connector()->withMockClient($mock);
            self::assertSame('Shared Laravel PSR-16 entry', $client->content()->pages()->find('willkommen')->title);
        }
        $mock->assertSentCount(1);
    }

    private function pageClient(MockClient $mock): MembergyClient
    {
        $this->app->forgetScopedInstances();
        $client = $this->app->make(MembergyClient::class);
        $client->connector()->withMockClient($mock);

        return $client;
    }

    /** @return TestResponse<Response> */
    private function visitWebsite(string $uri): TestResponse
    {
        $this->app->forgetScopedInstances();

        return $this->get($uri)->assertOk();
    }

    private function pageResponse(string $title): MockResponse
    {
        $payload = contractFixture('pages/show.json');
        $payload['data']['title'] = $title;

        return MockResponse::make($payload, headers: guestWebsiteCacheHeaders());
    }

    private static function waitForMarker(string $marker): void
    {
        $deadline = hrtime(true) + 3_000_000_000;
        do {
            clearstatcache(true, $marker);
            if (is_file($marker)) {
                return;
            }
            usleep(10_000);
        } while (hrtime(true) < $deadline);

        self::fail('The other cache worker did not reach the refresh in time.');
    }
}

/** Observes a failed acquisition on the native file lock shared by both workers. */
final class ContentionObservedFileStore extends FileStore
{
    public function add($key, $value, $seconds): bool
    {
        $acquired = parent::add($key, $value, $seconds);
        if (! $acquired && str_starts_with($key, 'file-store-lock:')) {
            touch(dirname($this->getDirectory()).'/contended');
        }

        return $acquired;
    }
}
