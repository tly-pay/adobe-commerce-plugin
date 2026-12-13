<?php

declare(strict_types=1);

namespace TlyPay\Payment\Controller\Adminhtml\Connect;

use Magento\Framework\Controller\Result\Redirect;

/**
 * Returns a connection action to the Settings tab with its non-sensitive result. `tly_popup` marks a
 * page that relays the result to the opener tab and closes: `1` in the connection popup, `unknown`
 * when the window is unknown (popup null, a return without a pending authorization), where a tab that
 * cannot close goes on to the same result without the mark. `tly_attempt` echoes the public tab
 * nonce at the start of the state, so only the tab that opened the popup takes its result.
 */
trait FinishesConnection
{
    private function finish(int $websiteId, string $result, string $retry = '', ?bool $popup = false,
        string $attempt = ''): Redirect
    {
        $query = ['website' => $websiteId, 'tly_result' => $result];
        if ($retry !== '') {
            $query['tly_retry'] = $retry;
        }
        if ($popup !== false) {
            $query['tly_popup'] = $popup === null ? 'unknown' : '1';
            if (preg_match('/\A[0-9a-f]{16}\z/D', $attempt) === 1) {
                $query['tly_attempt'] = $attempt;
            }
        }
        $redirect = $this->resultRedirectFactory->create();
        $redirect->setPath('tlypay/index/settings', ['_query' => $query]);
        $redirect->setHeader('Cache-Control', 'no-store', true);
        $redirect->setHeader('Referrer-Policy', 'no-referrer', true);
        return $redirect;
    }
}
