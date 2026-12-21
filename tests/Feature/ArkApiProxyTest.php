<?php

namespace Tests\Feature;

use App\Http\Controllers\Dashboard\ArkController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ArkApiProxyTest extends TestCase
{
    public function test_recent_arks_are_fetched_server_side(): void
    {
        config(['services.dark.admin_api_url' => 'http://10.20.30.20:8000']);
        Http::fake([
            'http://10.20.30.20:8000/api/v1/arks/recent*' => Http::response([
                'arks' => [],
            ]),
        ]);

        $response = (new ArkController())->recentApiData(
            Request::create('/dashboard/arks/api/recent?limit=5', 'GET')
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['arks' => []], json_decode($response->getContent(), true));
        Http::assertSent(function ($request) {
            return $request->url() === 'http://10.20.30.20:8000/api/v1/arks/recent?limit=5';
        });
    }

    public function test_ark_count_is_fetched_server_side(): void
    {
        config(['services.dark.admin_api_url' => 'http://10.20.30.20:8000']);
        Http::fake([
            'http://10.20.30.20:8000/api/v1/arks/count' => Http::response(['count' => 42]),
        ]);

        $response = (new ArkController())->countApiData();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['count' => 42], json_decode($response->getContent(), true));
        Http::assertSent(function ($request) {
            return $request->url() === 'http://10.20.30.20:8000/api/v1/arks/count';
        });
    }

    public function test_metadata_is_fetched_server_side(): void
    {
        config(['services.dark.resolver_api_url' => 'http://10.20.30.20:8002']);
        Http::fake([
            'http://10.20.30.20:8002/api/v1/arks/*' => Http::response(
                '{"title":"Example"}',
                200,
                ['Content-Type' => 'application/json']
            ),
        ]);

        $response = (new ArkController())->metadataApiData(
            Request::create(
                '/dashboard/arks/api/metadata?pid=ark%3A%2F12345%2Fexample',
                'GET'
            )
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('{"title":"Example"}', $response->getContent());
        Http::assertSent(function ($request) {
            return $request->url() ===
                'http://10.20.30.20:8002/api/v1/arks/ark:/12345/example?metadata=original';
        });
    }
    public function test_recent_events_keep_creation_fields_and_bound_the_limit(): void
    {
        config(['services.dark.admin_api_url' => 'http://admin.test/']);
        $event = [
            'pid' => 'ark:12345/item', 'naan' => '12345', 'name' => 'item',
            'owner' => 'wallet', 'url' => 'https://example.org/item', 'cid' => 'initial-l1',
        ];
        Http::fake(['*' => Http::response(['arks' => [$event]])]);

        foreach ([0 => 1, 200 => 100] as $input => $limit) {
            $response = (new ArkController())->recentApiData(Request::create('/', 'GET', ['limit' => $input]));
            $this->assertSame([$event], $response->getData(true)['arks']);
            Http::assertSent(function ($request) use ($limit) {
                return $request->url() === "http://admin.test/api/v1/arks/recent?limit=$limit";
            });
        }
    }

    public function test_upstream_errors_are_distinct_from_zero_or_empty_results(): void
    {
        config(['services.dark.admin_api_url' => 'http://admin.test']);
        Http::fakeSequence()
            ->push('private error', 503)
            ->push('{"arks":{}}')
            ->push(['arks' => [['pid' => 'incomplete']]])
            ->push(['count' => -1])
            ->push('<html>login</html>')
            ->push(['count' => 0]);

        $controller = new ArkController();
        foreach ([503, 502, 502] as $status) {
            $response = $controller->recentApiData(Request::create('/'));
            $this->assertSame($status, $response->status());
            $this->assertStringNotContainsString('private error', $response->getContent());
            $this->assertArrayNotHasKey('arks', $response->getData(true));
        }
        $this->assertSame(502, $controller->countApiData()->status());
        $this->assertSame(502, $controller->countApiData()->status());
        $this->assertSame(['count' => 0], $controller->countApiData()->getData(true));
    }

    public function test_original_l2_keeps_its_bytes_and_is_sandboxed_even_on_direct_access(): void
    {
        config(['services.dark.resolver_api_url' => 'http://resolver.test/']);
        $xml = "<?xml version=\"1.0\"?>\r\n<title>São 📘 &amp; 東京</title>\r\n";
        Http::fake(['*' => Http::response($xml, 200, ['Content-Type' => 'application/xml; charset=utf-8'])]);

        $request = Request::create('/', 'GET', ['pid' => 'ark:12345/path/name?x#y']);
        $response = (new ArkController())->metadataApiData($request);
        $this->assertSame($xml, $response->getContent());
        $this->assertSame('application/xml; charset=utf-8', $response->headers->get('Content-Type'));
        $this->assertSame("sandbox; default-src 'none'", $response->headers->get('Content-Security-Policy'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        Http::assertSent(function ($request) {
            return $request->url() === 'http://resolver.test/api/v1/arks/ark:12345/path/name%3Fx%23y?metadata=original';
        });
    }

    public function test_metadata_errors_and_redirects_never_return_upstream_content(): void
    {
        config(['services.dark.resolver_api_url' => 'http://resolver.test']);
        Http::fakeSequence()
            ->push('private', 404)
            ->push('private', 503)
            ->push('private', 302, ['Location' => 'https://example.org/']);

        $request = Request::create('/', 'GET', ['pid' => 'ark:12345/example']);
        foreach ([404, 503, 502] as $status) {
            $response = (new ArkController())->metadataApiData($request);
            $this->assertSame($status, $response->status());
            $this->assertStringNotContainsString('private', $response->getContent());
        }
        Http::assertSentCount(3);
    }

    public function test_invalid_paths_and_unconfigured_services_do_not_make_requests(): void
    {
        Http::fake();
        config(['services.dark.admin_api_url' => '', 'services.dark.resolver_api_url' => 'http://resolver.test']);
        $controller = new ArkController();
        foreach (['other', 'ark:12345/', 'ark:12345/../path'] as $pid) {
            $this->assertSame(422, $controller->metadataApiData(Request::create('/', 'GET', ['pid' => $pid]))->status());
        }
        config(['services.dark.resolver_api_url' => '']);
        $this->assertSame(503, $controller->metadataApiData(Request::create('/', 'GET', ['pid' => 'ark:12345/item']))->status());
        $this->assertSame(503, $controller->countApiData()->status());
        $this->assertSame(503, $controller->recentApiData(Request::create('/'))->status());
        Http::assertNothingSent();
    }
}
