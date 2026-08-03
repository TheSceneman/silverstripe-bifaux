<?php

namespace TheSceneman\Bifaux\Client;

use Http\Discovery\Psr17FactoryDiscovery;
use LogicException;
use SilverStripe\Control\Director;
use SilverStripe\Core\Injector\Factory;
use Silverstripe\Search\Client\Client;
use TheSceneman\Bifaux\Bifaux;

/**
 * Builds the vendor search client over Bifaux's in-process PSR-18 client, so the real
 * Silverstripe\Search\Client\Client (URL building, JSON encoding, headers) still runs — only
 * the network hop is replaced.
 */
class BifauxClientFactory implements Factory
{

    /**
     * Native parameter type omitted deliberately: Injector's Factory interface declares this
     * untyped, and narrowing a parameter type in an implementation is a fatal error.
     *
     * @param string $service
     */
    public function create($service, array $params = []): ?object
    {
        // Last line of defence. Dev mode is already gated on `environment: dev` in yml, so
        // reaching here on live means something is badly misconfigured — fail loudly rather
        // than quietly serving fabricated search results to the public.
        if (Director::isLive()) {
            throw new LogicException(
                'Bifaux is a mock search backend and must never serve a live environment. '
                . 'Remove BIFAUX_MOCK_SEARCH from the environment.'
            );
        }

        return new Client(
            new BifauxClient(Bifaux::singleton()),
            Psr17FactoryDiscovery::findRequestFactory(),
            Psr17FactoryDiscovery::findStreamFactory(),
        );
    }

}
