Upgrade from 3.x to 4.0
=======================

Version 4 requires PHP 8.1 or later, the PHP cURL and DOM extensions, and Symfony 6.4, 7 or 8. For a Symfony 3 or 4 application, stay on `nzo/grabber-bundle:^3.0` and use the [3.x documentation](https://github.com/nayzo/NzoGrabberBundle/tree/3.x#readme).

1. Inject the service
---------------------

Replace controller calls to `$this->get('nzo_grabber.grabber')` with injection of `Nzo\GrabberBundle\Grabber\Grabber`. The `nzo_grabber.grabber` service ID remains available for explicit service wiring, but it is private. Without Flex, register the bundle in `config/bundles.php`.

If you instantiate `Grabber` yourself, pass a `Symfony\Contracts\HttpClient\HttpClientInterface`. The bundle's service uses `CurlHttpClient` wrapped in `NoPrivateNetworkHttpClient`; constructing a `Grabber` yourself does not add that protection. Goutte is no longer required.

2. Review which URLs are discovered and fetched
-----------------------------------------------

- The crawler stays on the starting URL's origin by default. `www.example.com` and `example.com` are distinct, as are different schemes and non-default ports. This rule also applies to redirects. Cross-origin crawling can be enabled with `same_origin: false`, without disabling the bundle's private-network guard.
- Crawls are bounded by depth, request count, timeout, response size and result count. Review the defaults in the [configuration reference](README.md#configuration-reference) if you expect to index more than a few pages.
- Results are normalized absolute URLs without fragments. Query strings and meaningful trailing slashes are retained. Exact URL exclusions must be absolute; extension exclusions now apply to the path even if a query string follows it. Filters also apply to redirect targets.
- Asset methods resolve links from the document instead of the domain root and return each normalized asset URL only once. Version 3 returned each occurrence. `grabCss()` returns stylesheet links by their `rel` attribute rather than by a `.css` suffix. This includes extensionless stylesheet URLs and excludes unrelated tags such as icons. Asset methods still report external URLs without downloading those files.

3. Handle failures explicitly
-----------------------------

An invalid starting or exclusion URL throws `\InvalidArgumentException`. Failure to load the starting document now throws `Nzo\GrabberBundle\Exception\CrawlException` instead of a seed-only result or an underlying HTTP client error. Child page failures do not stop a recursive crawl and the discovered URLs remain in the result.

4. Update subclasses and integrations
-------------------------------------

- The public crawl and asset methods have native parameter and return types. Update overrides to use compatible signatures.
- Replace `grabExtrat()` with `grabAssets()`. The old spelling remains as a deprecated alias.
- The stateful helper methods `addHost()`, `addHostCss()`, `getDomain()`, `cleanArray()` and `notInExculde()` have been removed. Crawl state is internal to each call.
- The old `DependencyInjection\NzoGrabberExtension` class and `Resources/config/services.yml` file have been replaced by configuration and service registration in `NzoGrabberBundle`.
