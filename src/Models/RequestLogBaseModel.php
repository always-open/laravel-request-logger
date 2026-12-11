<?php

namespace AlwaysOpen\RequestLogger\Models;

use AlwaysOpen\RequestLogger\Observers\RequestLogObserver;
use GuzzleHttp\Psr7\Request;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Psr\Http\Message\ResponseInterface;

/**
 * AlwaysOpen\RequestLogger\Models\RequestLogBaseModel
 *
 * @property string|null          $path
 * @property string|null          $params
 * @property string               $http_method
 * @property int|null             $response_code
 * @property array|string|null    $body
 * @property array|string|null    $request_headers
 * @property array|string|null    $response
 * @property array|string|null    $response_headers
 * @property string|null          $exception
 * @property \Carbon\CarbonInterface|null $occurred_at
 */
#[ObservedBy(RequestLogObserver::class)]
class RequestLogBaseModel extends Model
{
    public const REDACTED = '[REDACTED]';

    /**
     * Headers whose values are never stored. Matched case-insensitively and
     * extended (never replaced) by the request-logger.redact_headers config.
     */
    public const REDACT_HEADERS = [
        'Authorization',
        'Proxy-Authorization',
        'Cookie',
        'Set-Cookie',
        'X-Api-Key',
        'X-Auth-Token',
    ];

    protected $casts = [
        'occurred_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'body' => 'json',
        'request_headers' => 'json',
        'response' => 'json',
        'response_headers' => 'json',
    ];

    protected $guarded = [
        'created_at',
        'updated_at',
    ];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    public static function make(array $props) : static
    {
        /** @phpstan-ignore-next-line */
        return new static($props + ['occurred_at' => now()]);
    }

    public static function makeFromGuzzle(Request $request) : static
    {
        /** @phpstan-ignore-next-line */
        $instance = new static();
        $instance->occurred_at = now();
        $instance->params = $request->getUri()->getQuery();
        $instance->path = $request->getUri()->getPath();
        $instance->http_method = $request->getMethod();
        $instance->body = $request->getBody()->getContents();
        $instance->request_headers = $request->getHeaders();

        return $instance;
    }

    public function updateFromResponse(ResponseInterface $response): self
    {
        $this->response = json_decode($response->getBody()->getContents(), true);
        $this->response_code = $response->getStatusCode();
        $this->response_headers = $response->getHeaders();

        $this->save();

        return $this;
    }

    /**
     * Redact credential headers on every write path (constructor, make(),
     * makeFromGuzzle(), updateFromResponse() and direct assignment).
     */
    public function setAttribute($key, $value)
    {
        if (in_array($key, ['request_headers', 'response_headers'], true) && is_array($value)) {
            $value = static::redactHeaders($value);
        }

        return parent::setAttribute($key, $value);
    }

    protected static function redactHeaders(array $headers) : array
    {
        $redact = array_map(
            'strtolower',
            array_merge(self::REDACT_HEADERS, (array) config('request-logger.redact_headers', [])),
        );

        foreach ($headers as $name => $value) {
            if (in_array(strtolower((string) $name), $redact, true)) {
                $headers[$name] = is_array($value) ? [self::REDACTED] : self::REDACTED;
            }
        }

        return $headers;
    }
}
