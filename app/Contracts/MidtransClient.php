<?php

namespace App\Contracts;

/**
 * Thin seam over the Midtrans Core API `charge` call.
 *
 * The concrete SDK implementation is bound in the service container so tests
 * can swap in a fake without touching Midtrans' static SDK classes.
 */
interface MidtransClient
{
    /**
     * Create a Midtrans transaction (Core API `/v2/charge`).
     *
     * @param  array<string, mixed>  $payload
     * @return object The decoded Midtrans response (SDK returns an object).
     */
    public function charge(array $payload): object;

    /**
     * Create a Midtrans Snap transaction (`/snap/v1/transactions`).
     *
     * @param  array<string, mixed>  $payload
     * @return object The decoded Midtrans Snap response (contains token and redirect_url).
     */
    public function createSnapTransaction(array $payload): object;

    /**
     * Cancel a pending Midtrans transaction (Core API `/v2/{id}/cancel`).
     *
     * Used when a customer abandons a QRIS payment so the pending charge does
     * not linger on the gateway. Cancelling an already-settled transaction is
     * rejected by Midtrans; callers treat this as best-effort, so the raw
     * gateway response is discarded and failures surface as exceptions.
     */
    public function cancel(string $transactionId): void;

    /**
     * Expire a pending Midtrans transaction (Core API `/v2/{id}/expire`).
     *
     * Used as a fallback when a payment channel rejects `/cancel` so the
     * pending invoice is immediately closed at Midtrans.
     */
    public function expire(string $transactionId): void;

    /**
     * Refund a settled transaction (Core API `/v2/{id}/refund`).
     *
     * @param  string  $transactionId  Order ID or gateway transaction ID
     * @param  int  $amount  Refund amount in IDR
     * @param  string  $reason  Reason for refund
     * @return object Decoded Midtrans response
     */
    public function refund(string $transactionId, int $amount, string $reason): object;
}
