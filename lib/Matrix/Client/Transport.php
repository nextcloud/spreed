<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Matrix\Client;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use OCA\Talk\Matrix\Client\Exception\ForbiddenException;
use OCA\Talk\Matrix\Client\Exception\MatrixException;
use OCA\Talk\Matrix\Client\Exception\RateLimitedException;
use OCA\Talk\Matrix\Client\Exception\TransportException;
use OCA\Talk\Matrix\Client\Exception\UnknownTokenException;
use OCA\Talk\Matrix\Client\Util\Canonical;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;

/**
 * Thin JSON transport over PSR-18. Knows the homeserver base URL, the access
 * token and how to turn Matrix error responses into exceptions. Only ever
 * contacts the configured base URL, except for downloads it redirects.
 */
final class Transport {
	/** Retries of PUT requests, which are idempotent through their transaction id */
	public const MAX_RETRIES = 2;
	/** Milliseconds to wait at most before a retry */
	public const MAX_RETRY_DELAY = 2000;
	/** Redirects of a download, for example to a CDN */
	private const MAX_REDIRECTS = 5;

	private string $baseUrl;
	private ?string $accessToken = null;
	/** @var \Closure(int): void */
	private \Closure $sleep;

	public function __construct(
		string $baseUrl,
		private readonly ClientInterface $http,
		private readonly RequestFactoryInterface $requestFactory,
		private readonly StreamFactoryInterface $streamFactory,
	) {
		$this->baseUrl = mb_rtrim($baseUrl, '/');
		$this->sleep = static fn (int $milliseconds) => usleep($milliseconds * 1000);
	}

	/** @param \Closure(int): void $sleep Called with the milliseconds to wait before a retry */
	public function setSleep(\Closure $sleep): void {
		$this->sleep = $sleep;
	}

	public function withAccessToken(#[\SensitiveParameter] ?string $token): self {
		$clone = clone $this;
		$clone->accessToken = $token;
		return $clone;
	}

	/**
	 * @param array<string, string|int|null> $query Parameters with null values are skipped
	 * @return array<string, mixed>
	 * @throws MatrixException
	 */
	public function get(string $path, array $query = []): array {
		return $this->request('GET', self::withQuery($path, $query), null);
	}

	/**
	 * @param array<string, mixed> $body
	 * @return array<string, mixed>
	 * @throws MatrixException
	 */
	public function post(string $path, array $body = []): array {
		return $this->request('POST', $path, $body);
	}

	/**
	 * Response decoded as objects, for signed JSON, see {@see Util\Canonical}
	 *
	 * @param array<string, mixed> $body
	 * @throws MatrixException
	 */
	public function postForObject(string $path, array $body = []): \stdClass {
		$decoded = $this->decode($this->send('POST', $path, $body), false);
		return $decoded instanceof \stdClass ? $decoded : new \stdClass();
	}

	/**
	 * Undecoded response, for callers that decode parts of it again as objects
	 *
	 * @param array<string, string|int|null> $query
	 * @throws MatrixException
	 */
	public function getBody(string $path, array $query = []): string {
		return (string)$this->send('GET', self::withQuery($path, $query), null)->getBody();
	}

	/** @param array<string, string|int|null> $query Parameters with null values are left out */
	private static function withQuery(string $path, array $query): string {
		$query = array_filter($query, static fn (string|int|null $value): bool => $value !== null);
		return $query !== [] ? $path . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : $path;
	}

	/**
	 * @param bool $associative False to keep JSON objects as objects
	 * @throws TransportException
	 */
	public static function decodeBody(string $content, bool $associative = true, int $status = 0): mixed {
		if ($content === '') {
			return $associative ? [] : new \stdClass();
		}
		try {
			return $associative ? json_decode($content, true, 512, JSON_THROW_ON_ERROR) : Canonical::decodeObjects($content);
		} catch (\JsonException $e) {
			throw new TransportException('Homeserver returned invalid JSON', $status, '', [], $e);
		}
	}

	/**
	 * Retried when rate limited or on server errors
	 *
	 * @param array<string, mixed> $body
	 * @return array<string, mixed>
	 * @throws MatrixException
	 */
	public function put(string $path, array $body = []): array {
		for ($attempt = 0; ; $attempt++) {
			try {
				return $this->request('PUT', $path, $body);
			} catch (MatrixException $e) {
				$retryable = $e->getHttpStatus() === 429 || $e->getHttpStatus() >= 500;
				if (!$retryable || $attempt >= self::MAX_RETRIES) {
					throw $e;
				}
				$delay = ($e instanceof RateLimitedException ? $e->getRetryAfterMs() : null) ?? 500;
				($this->sleep)(min(self::MAX_RETRY_DELAY, $delay));
			}
		}
	}

	/**
	 * @return array<string, mixed>
	 * @throws MatrixException
	 */
	public function delete(string $path): array {
		return $this->request('DELETE', $path, null);
	}

	/**
	 * Upload a file to the media repository
	 *
	 * @return string Content URI
	 * @throws MatrixException
	 */
	public function upload(StreamInterface $content, string $contentType, string $fileName): string {
		$query = $fileName !== '' ? '?filename=' . rawurlencode($fileName) : '';
		$request = $this->requestFactory->createRequest('POST', $this->baseUrl . '/_matrix/media/v3/upload' . $query)
			->withHeader('Accept', 'application/json')
			->withHeader('Content-Type', $contentType)
			->withBody($content);
		if ($this->accessToken !== null) {
			$request = $request->withHeader('Authorization', 'Bearer ' . $this->accessToken);
		}
		try {
			$response = $this->http->sendRequest($request);
		} catch (ClientExceptionInterface $e) {
			throw new TransportException('Homeserver unreachable: ' . $e->getMessage(), 0, '', [], $e);
		}
		if ($response->getStatusCode() >= 300) {
			throw $this->toException($response);
		}
		return (string)($this->decode($response)['content_uri'] ?? '');
	}

	/**
	 * Raw response of a GET request, the body is not read. The homeserver may
	 * redirect to another server.
	 *
	 * @throws MatrixException
	 */
	public function download(string $path): ResponseInterface {
		return $this->send('GET', $path, null, true);
	}

	/**
	 * Send a GET request and follow redirects, the access token is only sent to
	 * the server of the request
	 *
	 * @throws ClientExceptionInterface
	 * @throws TransportException
	 */
	public static function sendWithRedirects(ClientInterface $http, RequestInterface $request): ResponseInterface {
		for ($redirects = 0; ; $redirects++) {
			$response = $http->sendRequest($request);
			$status = $response->getStatusCode();
			$location = $response->getHeaderLine('Location');
			if (!in_array($status, [301, 302, 303, 307, 308], true) || $location === '') {
				return $response;
			}
			try {
				$uri = UriResolver::resolve($request->getUri(), new Uri($location));
			} catch (\InvalidArgumentException $e) {
				throw new TransportException('Invalid redirect', $status, '', [], $e);
			}
			if ($redirects === self::MAX_REDIRECTS || !in_array($uri->getScheme(), ['http', 'https'], true)) {
				throw new TransportException('Redirect is not allowed', $status);
			}
			if (!self::isSameServer($request->getUri(), $uri)) {
				$request = $request->withoutHeader('Authorization');
			}
			$request = $request->withUri($uri);
		}
	}

	public static function isSameServer(UriInterface $a, UriInterface $b): bool {
		return $a->getScheme() === $b->getScheme() && $a->getHost() === $b->getHost() && $a->getPort() === $b->getPort();
	}

	/**
	 * @param array<string, mixed>|null $body
	 * @return array<string, mixed>
	 * @throws MatrixException
	 */
	private function request(string $method, string $path, ?array $body): array {
		return $this->decode($this->send($method, $path, $body));
	}

	/**
	 * @param array<string, mixed>|null $body
	 * @throws MatrixException
	 */
	private function send(string $method, string $path, ?array $body, bool $followRedirects = false): ResponseInterface {
		$request = $this->requestFactory->createRequest($method, $this->baseUrl . $path)
			->withHeader('Accept', 'application/json');
		if ($this->accessToken !== null) {
			$request = $request->withHeader('Authorization', 'Bearer ' . $this->accessToken);
		}
		if ($body !== null) {
			$json = json_encode($body === [] ? new \stdClass() : $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
			$request = $request->withHeader('Content-Type', 'application/json')
				->withBody($this->streamFactory->createStream($json));
		}

		try {
			$response = $followRedirects ? self::sendWithRedirects($this->http, $request) : $this->http->sendRequest($request);
		} catch (ClientExceptionInterface $e) {
			throw new TransportException('Homeserver unreachable: ' . $e->getMessage(), 0, '', [], $e);
		}

		if ($response->getStatusCode() >= 300) {
			throw $this->toException($response);
		}
		return $response;
	}

	/**
	 * @return ($associative is true ? array<string, mixed> : mixed)
	 * @throws TransportException
	 */
	private function decode(ResponseInterface $response, bool $associative = true): mixed {
		$decoded = self::decodeBody((string)$response->getBody(), $associative, $response->getStatusCode());
		return !$associative || is_array($decoded) ? $decoded : [];
	}

	private function toException(ResponseInterface $response): MatrixException {
		$status = $response->getStatusCode();
		try {
			$body = $this->decode($response);
		} catch (TransportException) {
			$body = [];
		}
		if (!isset($body['errcode']) && !isset($body['error'])) {
			return new TransportException('Unexpected response from homeserver: HTTP ' . $status, $status, '', $body);
		}

		$errcode = (string)($body['errcode'] ?? '');
		$message = (string)($body['error'] ?? ('HTTP ' . $status));
		return match ($errcode) {
			'M_FORBIDDEN' => new ForbiddenException($message, $status, $errcode, $body),
			'M_UNKNOWN_TOKEN', 'M_MISSING_TOKEN' => new UnknownTokenException($message, $status, $errcode, $body),
			'M_LIMIT_EXCEEDED' => new RateLimitedException($message, $status, $errcode, $body),
			default => new MatrixException($message, $status, $errcode, $body),
		};
	}
}
