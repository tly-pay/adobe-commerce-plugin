<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

use Magento\Csp\Model\Policy\FetchPolicy;

/**
 * The CSP additions of the pages that run the embedded Widget (checkout in embedded mode and the
 * local payment page). Magento 2.4.7 and later enforce CSP on these payment pages, so every source
 * the Widget loads or contacts from the host page is listed, and nothing else:
 *
 * - The Checkout (Widget) Origin of the installation's site serves the loader, its content-hashed
 *   core and lazy wallet SDK modules (`script-src`) and the Consumer API the Widget calls, including
 *   the Store logo and the background download of the SDK modules (`connect-src`). The Widget never
 *   calls the API Origin; only this module's server does.
 * - The Widget's token, network, wallet and brand images come from the TLY Pay asset CDN, the Store
 *   logo is shown from a `blob:` URL and injected wallets announce `data:` icons (`img-src`).
 * - The Widget styles its closed shadow root with a `<style>` element (`style-src 'unsafe-inline'`).
 * - Its risk check runs in a `blob:` Worker; Magento has no `worker-src`, so browsers use `child-src`.
 * - Third-party hosts the Widget contacts only when the customer pays through WalletConnect: the
 *   WalletConnect relay (WebSocket), WalletConnect Verify (a hidden frame) and, for TRON, the TronGrid
 *   mainnet FullNode the Checkout build is configured with. They and the asset CDN are compiled into
 *   the Widget for both sites and have no release constant.
 */
final class WidgetCsp
{
    public const WALLETCONNECT_RELAY = 'wss://relay.walletconnect.org';
    public const WALLETCONNECT_VERIFY = 'https://verify.walletconnect.org';
    public const TRON_FULL_NODE = 'https://api.trongrid.io';
    public const ASSET_CDN = 'https://cdn.tlypay.com';

    /**
     * @param Release|null $release The release with the Origins of the installation's site.
     * @return list<FetchPolicy> No policy for an incomplete release, so the Widget cannot load.
     */
    public static function policies(?Release $release): array
    {
        if ($release === null) {
            return [];
        }
        return [
            new FetchPolicy('script-src', false, [$release->widgetOrigin]),
            new FetchPolicy('connect-src', false,
                [$release->widgetOrigin, self::WALLETCONNECT_RELAY, self::TRON_FULL_NODE]),
            new FetchPolicy('img-src', false, [self::ASSET_CDN], ['blob', 'data']),
            new FetchPolicy('style-src', false, [], [], false, true),
            new FetchPolicy('frame-src', false, [self::WALLETCONNECT_VERIFY]),
            new FetchPolicy('child-src', false, [], ['blob']),
        ];
    }
}
