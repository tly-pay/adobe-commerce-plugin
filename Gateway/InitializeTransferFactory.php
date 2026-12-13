<?php

declare(strict_types=1);

namespace TlyPay\Payment\Gateway;

use Magento\Payment\Gateway\Http\TransferBuilder;
use Magento\Payment\Gateway\Http\TransferFactoryInterface;
use Magento\Payment\Gateway\Http\TransferInterface;

/** Passes the local Order snapshot to the Public API Gateway client. */
class InitializeTransferFactory implements TransferFactoryInterface
{
    public function __construct(private readonly TransferBuilder $builder)
    {
    }

    public function create(array $request): TransferInterface
    {
        return $this->builder->setBody($request)->build();
    }
}
