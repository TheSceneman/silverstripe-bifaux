<?php

namespace TheSceneman\Bifaux\Tests\Client;

use Http\Discovery\Psr17FactoryDiscovery;
use Psr\Http\Message\ResponseInterface;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Environment;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Forager\Service\IndexConfiguration;
use TheSceneman\Bifaux\Bifaux;
use TheSceneman\Bifaux\Client\BifauxClient;
use TheSceneman\Bifaux\Tests\Support\TestRecord;

class BifauxClientTest extends SapphireTest
{

    private ?Bifaux $bifaux = null;

    private ?BifauxClient $client = null;

    public function testSearchEndpointReturnsValidBifrostResponse(): void
    {
        $this->bifaux->addDocuments('main', [
            ['id' => 'r_1', 'record_id' => '1', 'record_base_class' => 'X', 'title' => 'Apple pie'],
            ['id' => 'r_2', 'record_id' => '2', 'record_base_class' => 'X', 'title' => 'Banana bread'],
        ]);

        $response = $this->send('POST', 'test-main/search', ['query' => 'apple']);

        $this->assertSame(200, $response->getStatusCode());

        $payload = json_decode((string) $response->getBody());
        $this->assertSame('test-main', $payload->meta->engine->name);
        $this->assertNotEmpty($payload->meta->request_id);
        $this->assertSame(1, $payload->meta->page->total_results);
        $this->assertSame('Apple pie', $payload->results[0]->title->raw);
    }

    public function testRequestsAreCaptured(): void
    {
        $this->bifaux->addDocuments('main', []);

        $this->send('POST', 'test-main/search', [
            'query' => 'apple',
            'filters' => ['all' => [['locale' => ['en_NZ']]]],
        ]);

        $captured = $this->bifaux->getLastSearchRequest();
        $this->assertNotNull($captured);
        $this->assertSame('apple', $captured->query);
        $this->assertSame(['en_NZ'], $captured->filters->all[0]->locale);

        $requests = $this->bifaux->getRequests();
        $this->assertCount(1, $requests);
        $this->assertSame('search', $requests[0]['endpoint']);
        $this->assertSame('test-main', $requests[0]['engine']);
    }

    public function testFailureQueueProducesErrorResponses(): void
    {
        $this->bifaux->addDocuments('main', [
            ['id' => 'r_1', 'title' => 'Apple'],
        ]);

        $this->bifaux->failNext(503);
        $this->bifaux->failNext(200, ['Engine on fire']);

        $first = $this->send('POST', 'test-main/search', ['query' => '']);
        $this->assertSame(503, $first->getStatusCode());
        $this->assertSame(['Bifaux simulated failure'], json_decode((string) $first->getBody())->errors);

        $second = $this->send('POST', 'test-main/search', ['query' => '']);
        $this->assertSame(200, $second->getStatusCode());
        $this->assertSame(['Engine on fire'], json_decode((string) $second->getBody())->errors);

        // Queue consumed — back to normal
        $third = $this->send('POST', 'test-main/search', ['query' => '']);
        $this->assertSame(200, $third->getStatusCode());
        $this->assertSame(1, json_decode((string) $third->getBody())->meta->page->total_results);
    }

    public function testSuggestionEndpointsReturnResults(): void
    {
        $this->bifaux->addDocuments('main', [
            ['id' => 'r_1', 'title' => 'Apple pie'],
            ['id' => 'r_2', 'title' => 'Banana bread'],
        ]);

        foreach (['query_suggestion', 'spelling_suggestion'] as $endpoint) {
            $response = $this->send('POST', sprintf('test-main/%s', $endpoint), ['query' => 'apple']);

            $this->assertSame(200, $response->getStatusCode());

            $payload = json_decode((string) $response->getBody());
            $this->assertCount(1, $payload->results);
            $this->assertSame('Apple pie', $payload->results[0]->raw);
        }
    }

    public function testClickEndpointAccepts(): void
    {
        $response = $this->send('POST', 'test-main/click', ['document_id' => 'r_1', 'request_id' => 'abc']);

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testUnknownEndpointReturns404(): void
    {
        $response = $this->send('GET', 'test-main/unknown_thing', null);

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testAutoSeedsFromIndexConfigWhenUnseeded(): void
    {
        $response = $this->send('POST', 'test-main/search', ['query' => 'mock']);

        $payload = json_decode((string) $response->getBody());
        // 10 generated docs for the single configured class, page size defaults to 10
        $this->assertSame(10, $payload->meta->page->total_results);
        $this->assertStringStartsWith('Mock TestRecord', $payload->results[0]->title->raw);
    }

    public function testAutoSeedIsSuppressedByExplicitSeeding(): void
    {
        // Explicitly seeding zero documents means "this index is empty on purpose"
        $this->bifaux->addDocuments('main', []);

        $response = $this->send('POST', 'test-main/search', ['query' => '']);

        $payload = json_decode((string) $response->getBody());
        $this->assertSame(0, $payload->meta->page->total_results);
    }

    public function testAutoSeedCanBeDisabled(): void
    {
        Config::modify()->set(Bifaux::class, 'default_documents_per_class', 0);

        $response = $this->send('POST', 'test-main/search', ['query' => '']);

        $payload = json_decode((string) $response->getBody());
        $this->assertSame(0, $payload->meta->page->total_results);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Environment::setEnv('BIFROST_ENGINE_PREFIX', 'test');

        Config::modify()->set(IndexConfiguration::class, 'indexes', [
            'main' => [
                'includeClasses' => [
                    TestRecord::class => [
                        'fields' => [
                            'title' => true,
                            'summary' => ['property' => 'Summary'],
                        ],
                    ],
                ],
            ],
        ]);

        $this->bifaux = Bifaux::create();
        $this->client = new BifauxClient($this->bifaux);
    }

    private function send(string $method, string $path, ?array $body): ResponseInterface
    {
        $request = Psr17FactoryDiscovery::findRequestFactory()->createRequest($method, $path);

        if ($body !== null) {
            $request = $request->withBody(
                Psr17FactoryDiscovery::findStreamFactory()->createStream(json_encode($body))
            );
        }

        return $this->client->sendRequest($request);
    }

}
