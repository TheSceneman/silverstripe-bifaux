<?php

namespace TheSceneman\Bifaux\Client;

use Http\Discovery\Psr17FactoryDiscovery;
use SilverStripe\Core\Injector\Factory;
use SilverStripe\Dev\TestOnly;
use Silverstripe\Search\Client\Client;
use TheSceneman\Bifaux\Bifaux;

/**
 * Builds the vendor search client over Bifaux's in-process PSR-18 client, so the real
 * Silverstripe\Search\Client\Client (URL building, JSON encoding, headers) still runs — only
 * the network hop is replaced.
 */
class BifauxClientFactory implements Factory, TestOnly
{

    /**
     * Native parameter type omitted deliberately: Injector's Factory interface declares this
     * untyped, and narrowing a parameter type in an implementation is a fatal error.
     *
     * @param string $service
     */
    public function create($service, array $params = []): ?object
    {
        return new Client(
            new BifauxClient(Bifaux::singleton()),
            Psr17FactoryDiscovery::findRequestFactory(),
            Psr17FactoryDiscovery::findStreamFactory(),
        );
    }

}
