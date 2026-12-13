<?php

declare(strict_types=1);

namespace TlyPay\Payment\Controller\Connect;

use Magento\Backend\Model\UrlInterface as BackendUrl;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;

/**
 * The registered connection callback `tlypay/connect/callback` of the platform registry.
 *
 * It needs no session token in the URL: it only forwards the shape-checked state and code into
 * the Admin, where the signed-in Admin session that started the connection completes it.
 */
class Callback implements HttpGetActionInterface
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly RedirectFactory $redirects,
        private readonly BackendUrl $backendUrl
    ) {
    }

    public function execute(): Redirect
    {
        $state = $this->request->getParam('state');
        $code = $this->request->getParam('code');
        $query = [
            'state' => is_string($state) && preg_match('/\A[A-Za-z0-9_-]{43}\z/D', $state) === 1 ? $state : '',
            'code' => is_string($code) && preg_match('/\Apca1\.[A-Za-z0-9._-]{1,512}\z/D', $code) === 1 ? $code : '',
        ];
        $result = $this->redirects->create();
        $result->setUrl($this->backendUrl->getUrl('tlypay/connect/complete',
            ['_nosecret' => true, '_query' => $query]));
        $result->setHeader('Cache-Control', 'no-store', true);
        $result->setHeader('Referrer-Policy', 'no-referrer', true);
        return $result;
    }
}
