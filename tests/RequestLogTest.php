<?php

namespace BluefynInternational\ShipEngine\Tests;

use AlwaysOpen\RequestLogger\Models\RequestLogBaseModel;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Orchestra;

class RequestLogTest extends Orchestra
{
    public function test_make_works()
    {
        $log = RequestLogBaseModel::make([
            'params' => 'test=true&log=everything',
            'body' => [],
            'http_method' => 'GET',
            'path' => '/test',
            'response' => [],
            'response_code' => 200,
        ]);

        $this->assertEquals(
            'test=true&log=everything',
            $log->params,
        );

        $this->assertEquals(
            200,
            $log->response_code,
        );

        $this->assertEquals(
            [],
            $log->response,
        );

        $this->assertNotNull($log->occurred_at);
    }

    public function test_subclass_sets_occurred_at_when_saving()
    {
        $log = new class extends RequestLogBaseModel {
            protected $table = 'test_logs';
        };

        $this->assertNull($log->occurred_at);

        $log::getEventDispatcher()->dispatch('eloquent.saving: '.$log::class, $log);

        $this->assertNotNull($log->occurred_at);
    }

    public function test_make_from_guzzle_works()
    {
        $request = new Request(
            'GET',
            '/v1/test?test=true&log=everything',
            [],
            "['hidden' => 'value',]",
        );

        $log = RequestLogBaseModel::makeFromGuzzle(
            $request
        );

        $this->assertEquals(
            'test=true&log=everything',
            $log->params,
        );

        $this->assertNull(
            $log->response_code,
        );

        $this->assertEquals(
            "['hidden' => 'value',]",
            $log->body,
        );
    }

    public function test_make_from_guzzle_redacts_credential_request_headers()
    {
        $request = new Request('GET', '/v1/test', [
            'Authorization' => 'Bearer secret-token',
            'x-api-key' => 'secret-key',
            'Content-Type' => 'application/json',
        ]);

        $log = RequestLogBaseModel::makeFromGuzzle($request);

        $this->assertSame(['[REDACTED]'], $log->request_headers['Authorization']);
        $this->assertSame(['[REDACTED]'], $log->request_headers['x-api-key']);
        $this->assertSame(['application/json'], $log->request_headers['Content-Type']);
        $this->assertStringNotContainsString('secret', $log->getAttributes()['request_headers']);
    }

    public function test_update_from_response_redacts_set_cookie()
    {
        Schema::create('test_logs', function (Blueprint $table) {
            $table->id();
            $table->string('path')->nullable();
            $table->string('params')->nullable();
            $table->string('http_method')->nullable();
            $table->unsignedSmallInteger('response_code')->nullable();
            $table->json('body')->nullable();
            $table->json('request_headers')->nullable();
            $table->json('response')->nullable();
            $table->json('response_headers')->nullable();
            $table->string('exception')->nullable();
            $table->timestamp('occurred_at', 3)->nullable();
            $table->timestamps(3);
        });

        $log = new class extends RequestLogBaseModel {
            protected $table = 'test_logs';
        };
        $log->path = '/v1/test';
        $log->http_method = 'GET';

        $log->updateFromResponse(new Response(200, [
            'Set-Cookie' => ['session=secret-session', 'remember=secret-remember'],
            'Content-Type' => 'application/json',
        ], '{"ok":true}'));

        $stored = DB::table('test_logs')->value('response_headers');

        $this->assertSame(
            ['Set-Cookie' => ['[REDACTED]'], 'Content-Type' => ['application/json']],
            json_decode($stored, true),
        );
    }

    public function test_direct_assignment_redacts_and_leaves_other_headers_untouched()
    {
        $log = RequestLogBaseModel::make([
            'request_headers' => ['proxy-authorization' => 'Basic abc', 'Accept' => 'text/html'],
        ]);
        $log->response_headers = ['COOKIE' => ['a=b'], 'X-Request-Id' => ['123']];

        $this->assertSame(['proxy-authorization' => '[REDACTED]', 'Accept' => 'text/html'], $log->request_headers);
        $this->assertSame(['COOKIE' => ['[REDACTED]'], 'X-Request-Id' => ['123']], $log->response_headers);
    }

    public function test_configured_extra_headers_are_redacted_alongside_defaults()
    {
        config(['request-logger.redact_headers' => ['X-Custom-Secret']]);

        $request = new Request('GET', '/v1/test', [
            'x-custom-secret' => 'secret-value',
            'Authorization' => 'Basic secret',
            'Accept' => 'application/json',
        ]);

        $log = RequestLogBaseModel::makeFromGuzzle($request);

        $this->assertSame(['[REDACTED]'], $log->request_headers['x-custom-secret']);
        $this->assertSame(['[REDACTED]'], $log->request_headers['Authorization']);
        $this->assertSame(['application/json'], $log->request_headers['Accept']);
    }
}
