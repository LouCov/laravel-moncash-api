<?php

namespace LouCov\LaravelMonCashApi\Services;

use LouCov\LaravelMonCashApi\Exceptions\MoncashRequestException;
use LouCov\LaravelMonCashApi\Http\MoncashClient;
use LouCov\LaravelMonCashApi\Models\Receiver;
use LouCov\LaravelMonCashApi\Responses\CustomerStatusResponse;
use LouCov\LaravelMonCashApi\Responses\PrefundedBalanceResponse;
use LouCov\LaravelMonCashApi\Responses\TransferStatusResponse;
use LouCov\LaravelMonCashApi\Support\Guard;

final class PrefundedService
{
    public function __construct(private readonly MoncashClient $client)
    {
    }

    public function transferStatus(string $reference): TransferStatusResponse
    {
        Guard::identifier($reference, 'Transfer reference', Receiver::REFERENCE_MAX_LENGTH);
        $reference = trim($reference);
        $data = $this->client->post('transfer_status', ['reference' => $reference], static function (array $body): void {
            if (!is_string($body['transStatus'] ?? null) || trim($body['transStatus']) === '') {
                throw new MoncashRequestException('MonCash transfer status response is malformed.');
            }
        });

        return new TransferStatusResponse(trim($data['transStatus']), $data);
    }

    public function balance(): PrefundedBalanceResponse
    {
        $data = $this->client->get('prefunded_balance', validator: static function (array $body): void {
            if (!is_array($body['balance'] ?? null)
                || (!is_int($body['balance']['balance'] ?? null)
                    && !is_float($body['balance']['balance'] ?? null)
                    && !(is_string($body['balance']['balance'] ?? null) && is_numeric($body['balance']['balance'])))) {
                throw new MoncashRequestException('MonCash prefunded balance response is malformed.');
            }
        });

        return new PrefundedBalanceResponse($data['balance'], $data);
    }

    public function customerStatus(string $account): CustomerStatusResponse
    {
        Guard::phoneNumber($account, 'Customer account');
        $data = $this->client->post('customer_status', ['account' => $account], static function (array $body): void {
            if (!is_array($body['customerStatus'] ?? null) || !is_array($body['customerStatus']['status'] ?? null)) {
                throw new MoncashRequestException('MonCash customer status response is malformed.');
            }
        });
        $details = $data['customerStatus'];
        $statuses = array_values(array_filter($details['status'], 'is_string'));

        return new CustomerStatusResponse(is_string($details['type'] ?? null) ? $details['type'] : null, $statuses, $data);
    }
}
