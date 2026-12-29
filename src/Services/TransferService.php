<?php

namespace LouCov\LaravelMonCashApi\Services;

use LouCov\LaravelMonCashApi\Exceptions\MoncashRequestException;
use LouCov\LaravelMonCashApi\Http\MoncashClient;
use LouCov\LaravelMonCashApi\Models\Receiver;
use LouCov\LaravelMonCashApi\Responses\TransferResponse;
use LouCov\LaravelMonCashApi\Support\Guard;
use LouCov\LaravelMonCashApi\Support\ResponseContext;

/**
 * Sends money to a MonCash account via the Transfert endpoint.
 *
 * Note: Transfert is never retried on network / 5xx failures — on a timeout,
 * missing field or inconsistent response, reconcile using
 * `$exception->transferReference()` before issuing another payout.
 */
class TransferService
{
    public function __construct(private readonly MoncashClient $client)
    {
    }

    public function send(Receiver $receiver): TransferResponse
    {
        $response = null;

        $data = $this->client->post(
            'transfer',
            $receiver->toArray(),
            validator: static function (array $payload) use ($receiver, &$response): void {
                $transfer = is_array($payload['transfer'] ?? null) ? $payload['transfer'] : [];
                $candidate = new TransferResponse(
                    transfer: $transfer,
                    raw: $payload,
                    sentReference: $receiver->reference,
                );

                if ($candidate->transactionId() === null) {
                    throw new MoncashRequestException(
                        'MonCash Transfert response did not contain a valid transaction_id.',
                        context: ResponseContext::redact($payload),
                    );
                }

                if (!$candidate->isSuccessful()) {
                    throw new MoncashRequestException(
                        'MonCash Transfert did not complete successfully.',
                        context: ResponseContext::redact($payload),
                    );
                }

                if ($candidate->amount() === null || $candidate->amount() !== $receiver->amount) {
                    throw new MoncashRequestException(
                        'MonCash Transfert response amount is missing or did not match the requested amount.',
                        context: ResponseContext::redact($payload),
                    );
                }

                $returnedReceiver = $candidate->receiver();
                if (
                    $returnedReceiver === null
                    || Guard::normalizePhone($returnedReceiver) !== Guard::normalizePhone($receiver->receiver)
                ) {
                    throw new MoncashRequestException(
                        'MonCash Transfert response receiver is missing or did not match the requested receiver.',
                        context: ResponseContext::redact($payload),
                    );
                }

                if (array_key_exists('reference', $transfer) && $transfer['reference'] !== null) {
                    $rawReference = $transfer['reference'];

                    if (
                        (!is_string($rawReference) && !is_int($rawReference))
                        || trim((string) $rawReference) !== $receiver->reference
                    ) {
                        throw new MoncashRequestException(
                            'MonCash Transfert response reference did not match the requested reference.',
                            context: ResponseContext::redact($payload),
                        );
                    }
                }

                $response = $candidate;
            },
            errorContext: ['transfer_reference' => $receiver->reference],
        );

        return $response ?? new TransferResponse(
            transfer: is_array($data['transfer'] ?? null) ? $data['transfer'] : [],
            raw: $data,
            sentReference: $receiver->reference,
        );
    }
}
