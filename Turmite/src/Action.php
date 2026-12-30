<?php

declare(strict_types=1);

namespace Turmite\FOSSBilling;

/**
 * What an IPN does.
 */
enum Action
{
    /** The payment is in progress. The transaction list of FOSSBilling does not need it. */
    case Drop;
    /** Keep the transaction as a record, and change nothing else. */
    case Record;
    case Credit;
    case Refund;
    /** The payment does not agree with the invoice. */
    case Reject;
}
