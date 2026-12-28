<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Matrix\Adapter;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use OCA\Talk\Matrix\Client\Transport;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\LocalServerException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;

/**
 * PSR-18 client on top of Nextcloud's IClientService so the Matrix library
 * inherits the instance's proxy, certificate bundle and local-address policy.
 * Only used with admin-configured homeserver base URLs and the servers they
 * redirect to, redirects are left to the caller. Request and response bodies
 * are streamed, so media is never held in memory completely.
 */
class HttpClient implements ClientInterface {
	/**
	 * @param bool $buffer Read the response completely into a temporary stream first, so the timeout is for all of it and an incomplete response is an error
	 * @param ?string $localUrl When Nextcloud allows local addresses, the only server that may have one
	 */
	public function __construct(
		private readonly IClientService $clientService,
		private readonly int $timeout = 30,
		private readonly bool $buffer = false,
		private readonly ?string $localUrl = null,
	) {
	}

	#[\Override]
	public function sendRequest(RequestInterface $request): ResponseInterface {
		$client = $this->clientService->newClient();
		$headers = [];
		foreach ($request->getHeaders() as $name => $values) {
			$headers[$name] = implode(', ', $values);
		}
		$options = [
			'headers' => $headers,
			'timeout' => $this->timeout,
			'http_errors' => false,
			'verify' => true,
			'allow_redirects' => false,
		];
		$buffer = $this->buffer ? (new HttpFactory())->createStreamFromFile('php://temp', 'w+b') : null;
		if ($buffer !== null) {
			$options['sink'] = $buffer;
		} else {
			$options['stream'] = true;
		}
		$body = $request->getBody();
		if ($body->getSize() !== 0 || in_array($request->getMethod(), ['POST', 'PUT', 'PATCH'], true)) {
			$options['body'] = $body;
		}

		try {
			$uri = $request->getUri();
			if ($this->localUrl !== null && !Transport::isSameServer(new Uri($this->localUrl), $uri)) {
				[$uri, $options['curl'][CURLOPT_RESOLVE]] = $this->pinPublicAddress($uri);
			}
			$response = match ($request->getMethod()) {
				'GET' => $client->get((string)$uri, $options),
				'POST' => $client->post((string)$uri, $options),
				'PUT' => $client->put((string)$uri, $options),
				'DELETE' => $client->delete((string)$uri, $options),
				'PATCH' => $client->patch((string)$uri, $options),
				'HEAD' => $client->head((string)$uri, $options),
				default => throw new NetworkException($request, 'Unsupported method ' . $request->getMethod()),
			};
		} catch (LocalServerException $e) {
			throw new NetworkException($request, 'Homeserver resolves to a local address which is not allowed: ' . $e->getMessage(), $e);
		} catch (\Throwable $e) {
			throw new NetworkException($request, $e->getMessage(), $e);
		}

		$buffer?->rewind();
		return new Response($response->getStatusCode(), $response->getHeaders(), $buffer ?? $response->getBody());
	}

	/**
	 * Nextcloud only checks this when local addresses are not allowed at all
	 *
	 * @return array{0: UriInterface, 1: list<string>} URL to request and the addresses cURL has to use for it, so the name can't resolve to others afterwards
	 * @throws LocalServerException
	 */
	private function pinPublicAddress(UriInterface $uri): array {
		$host = mb_rtrim(mb_trim($uri->getHost(), '[]'), '.');
		$isIp = filter_var($host, FILTER_VALIDATE_IP) !== false;
		if (!$isIp) {
			$host = idn_to_ascii($host) ?: '';
			$uri = $uri->withHost($host);
		}
		$ips = $isIp ? [$host] : $this->resolve($host);
		foreach ($ips as $ip) {
			if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
				throw new LocalServerException('Redirect to local address: ' . $ip);
			}
		}
		if ($ips === []) {
			throw new LocalServerException('No address found for: ' . $uri->getHost());
		}
		$port = $uri->getPort() ?? ($uri->getScheme() === 'https' ? 443 : 80);
		return [$uri, $isIp ? [] : [$host . ':' . $port . ':' . implode(',', $ips)]];
	}

	/**
	 * @return list<string>
	 */
	protected function resolve(string $host): array {
		return [...(gethostbynamel($host) ?: []), ...array_column(dns_get_record($host . '.', DNS_AAAA) ?: [], 'ipv6')];
	}
}
