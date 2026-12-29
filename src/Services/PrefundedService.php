<?php

namespace LouCov\LaravelMonCashApi\Services;

use LouCov\LaravelMonCashApi\Exceptions\MoncashRequestException;
use LouCov\LaravelMonCashApi\Http\MoncashClient;
use LouCov\LaravelMonCashApi\Models\Receiver;
use LouCov\LaravelMonCashApi\Responses\CustomerStatusResponse;
use LouCov\LaravelMonCashApi\Responses\PrefundedBalanceResponse;
use LouCov\LaravelMonCashApi\Responses\TransferStatusResponse;
use LouCov\LaravelMonCashApi\Support\Guard;
use LouCov\LaravelMonCashApi\Support\ResponseContext;

final class PrefundedService
{
    public function __construct(private readonly MoncashClient $client)
    {
    }

    public function transferStatus(string $reference): TransferStatusResponse
    {
        Guard::identifier($reference, 'Transfer reference', Receiver::REFERENCE_MAX_LENGTH);

        $data = $this->client->post('transfer_status', ['reference' => $reference], static function (#[\SensitiveParameter] array $body): void {
            if (!is_string($body['transStatus'] ?? null) || trim($body['transStatus']) === '') {
                throw new MoncashRequestException(
                    'MonCash transfer status response is malformed.',
                    context: ResponseContext::redact($body),
                );
            }
        });

        return new TransferStatusResponse(trim($data['transStatus']), $data);
    }

    public function balance(): PrefundedBalanceResponse
    {
        $response = null;

        $data = $this->client->get('prefunded_balance', validator: static function (#[\SensitiveParameter] array $body) use (&$response): void {
            if (!is_array($body['balance'] ?? null)) {
                throw new MoncashRequestException(
                    'MonCash prefunded balance response is malformed.',
                    context: ResponseContext::redact($body),
                );
            }

            $candidate = new PrefundedBalanceResponse($body['balance'], $body);
            if ($candidate->amount() === null) {
                throw new MoncashRequestException(
                    'MonCash prefunded balance response is malformed.',
                    context: ResponseContext::redact($body),
                );
            }

            $response = $candidate;
        });

        return $response ?? new PrefundedBalanceResponse((array) ($data['balance'] ?? []), $data);
    }

    public function customerStatus(string $account): CustomerStatusResponse
    {
        Guard::phoneNumber($account, 'Customer account');
        $data = $this->client->post('customer_status', ['account' => $account], static function (#[\SensitiveParameter] array $body): void {
            if (
                !is_array($body['customerStatus'] ?? null)
                || !is_array($body['customerStatus']['status'] ?? null)
                || !array_is_list($body['customerStatus']['status'])
            ) {
                throw new MoncashRequestException(
                    'MonCash customer status response is malformed.',
                    context: ResponseContext::redact($body),
                );
            }

            $details = $body['customerStatus'];
            if (array_key_exists('type', $details) && $details['type'] !== null && !is_string($details['type'])) {
                throw new MoncashRequestException(
                    'MonCash customer status response contained an invalid customer type.',
                    context: ResponseContext::redact($body),
                );
            }

            foreach ($details['status'] as $entry) {
                if (!is_string($entry) || trim($entry) === '') {
                    throw new MoncashRequestException(
                        'MonCash customer status response contained an invalid status entry.',
                        context: ResponseContext::redact($body),
                    );
                }
            }
        });
        $details = $data['customerStatus'];
        $statuses = array_values(array_map('trim', $details['status']));
        $type = is_string($details['type'] ?? null) && trim($details['type']) !== '' ? trim($details['type']) : null;

        return new CustomerStatusResponse($type, $statuses, $data);
    }
}
