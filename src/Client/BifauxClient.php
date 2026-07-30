<?php

namespace TheSceneman\Bifaux\Client;

use Http\Discovery\Psr17FactoryDiscovery;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use SilverStripe\Dev\TestOnly;
use stdClass;
use TheSceneman\Bifaux\Bifaux;
use TheSceneman\Bifaux\Response\ResponseBuilder;

/**
 * PSR-18 client that answers Bifröst API requests in-process. Registered (wrapped in the
 * vendor's Silverstripe\Search\Client\Client) as the `searchClient` Injector service, so every
 * real discoverer-bifrost class runs unchanged — only the HTTP hop is mocked.
 *
 * Routes: /{engine}/search, /{engine}/query_suggestion, /{engine}/spelling_suggestion,
 * /{engine}/click.
 */
class BifauxClient implements ClientInterface, TestOnly
{

    private Bifaux $bifaux;

    public function __construct(Bifaux $bifaux)
    {
        $this->bifaux = $bifaux;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        [$engineName, $endpoint] = $this->route($path);

        $rawBody = (string) $request->getBody();
        $body = $rawBody === '' ? null : json_decode($rawBody);

        $this->bifaux->captureRequest($request->getMethod(), $path, $engineName, $endpoint, $body);

        // Simulated failures consume the queue regardless of endpoint
        $failure = $this->bifaux->getFailureQueue()->pop();

        if ($failure) {
            return $this->jsonResponse($failure['status'], ['errors' => $failure['errors']]);
        }

        return match ($endpoint) {
            'search' => $this->search($engineName, $body ?? new stdClass()),
            'query_suggestion', 'spelling_suggestion' => $this->suggestions($engineName, $body),
            'click' => $this->jsonResponse(200, []),
            default => $this->jsonResponse(404, ['errors' => [sprintf('Unknown Bifaux endpoint: %s', $path)]]),
        };
    }

    private function search(string $engineName, stdClass $searchRequest): ResponseInterface
    {
        $this->bifaux->autoSeedIfEmpty($engineName);

        $result = $this->bifaux->getEngine()->search($engineName, $searchRequest);
        $json = ResponseBuilder::create()->build($result);

        return $this->rawJsonResponse(200, $json);
    }

    /**
     * Suggestions derived naively from matching documents' title fields — enough for the
     * vendor's QuerySuggestionsProcessor / SpellingSuggestionsProcessor ({results: [{raw}]})
     */
    private function suggestions(string $engineName, ?stdClass $body): ResponseInterface
    {
        $this->bifaux->autoSeedIfEmpty($engineName);

        $searchRequest = json_decode(json_encode([
            'query' => $body->query ?? '',
            'page' => ['current' => 1, 'size' => 5],
        ]));

        $result = $this->bifaux->getEngine()->search($engineName, $searchRequest);
        $suggestions = [];

        foreach ($result->getDocuments() as $document) {
            $title = $document['title']['raw'] ?? null;

            if (!is_string($title) || $title === '') {
                continue;
            }

            $suggestions[] = ['raw' => $title];
        }

        return $this->jsonResponse(200, [
            'meta' => ['request_id' => 'mock-suggestion-request'],
            'results' => $suggestions,
        ]);
    }

    /**
     * @return array{0: ?string, 1: ?string} engine name and endpoint
     */
    private function route(string $path): array
    {
        $segments = [];

        foreach (explode('/', $path) as $segment) {
            if ($segment === '') {
                continue;
            }

            $segments[] = $segment;
        }

        if (count($segments) < 2) {
            return [null, null];
        }

        $endpoint = array_pop($segments);
        $engineName = urldecode(array_pop($segments));

        return [$engineName, $endpoint];
    }

    private function jsonResponse(int $status, array $payload): ResponseInterface
    {
        return $this->rawJsonResponse($status, json_encode($payload ?: new stdClass(), JSON_THROW_ON_ERROR));
    }

    private function rawJsonResponse(int $status, string $json): ResponseInterface
    {
        $response = Psr17FactoryDiscovery::findResponseFactory()
            ->createResponse($status)
            ->withHeader('Content-Type', 'application/json;charset=utf-8');

        return $response->withBody(Psr17FactoryDiscovery::findStreamFactory()->createStream($json));
    }

}
