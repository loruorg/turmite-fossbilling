<?php

declare(strict_types=1);

namespace Turmite\FOSSBilling;

/**
 * Why the merchant must look at a payment.
 */
enum Note
{
    case None;
    case Partial;
    case Double;
    case Closed;
    case Short;
    case More;
    case Late;
    case Refunded;
    case RefundedBalance;

    public function text(): string
    {
        return match ($this) {
            self::None => '',
            self::Partial => __trans('Only a part arrived. The customer can send the rest to the same address.'),
            self::Double => __trans('The invoice was already paid. The money is on the balance of the client.'),
            self::Closed => __trans('The invoice was not open. The money is on the balance of the client.'),
            self::Short => __trans('The money is on the balance of the client, but it does not cover the invoice.'),
            self::More => __trans('More money arrived after the payment was finished.'),
            self::Late => __trans('This update is older than the last one. Nothing changed.'),
            self::Refunded => __trans('The payment was refunded.'),
            self::RefundedBalance => __trans('The payment was refunded, but it did not pay this invoice. Correct the balance of the client.'),
        };
    }
}
