<?php

namespace App\Enums;

enum RefundType: string
{
    case EWallet = 'ewallet';
    case Bank = 'bank';

    /**
     * Supported E-Wallet providers for refund disbursement.
     *
     * @return list<string>
     */
    public static function ewalletProviders(): array
    {
        return ['Dana', 'ShopeePay', 'GoPay', 'OVO'];
    }
}
