<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\User;
use App\Models\Order;
use GuzzleHttp\Client;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class PaymobService
{
    protected Client $client;
    protected string $paymobBaseUrl;
    protected ?string $apiKey;

    public function __construct()
    {
        $this->client = new Client([
            'verify' => true,
            'timeout' => 30,
            'connect_timeout' => 10,
        ]);

        $baseUrl = trim((string) config('services.paymob.base_url'));

        $this->paymobBaseUrl = $baseUrl !== ''
            ? rtrim($baseUrl, '/') . '/'
            : '';

        $this->apiKey = config('services.paymob.api_key');
    }

    /**
     * Authenticate with Paymob.
     */
    public function authenticate(): ?string
    {
        if (empty($this->apiKey) || empty($this->paymobBaseUrl)) {
            Log::error('Paymob configuration is incomplete.');
            return null;
        }

        try {
            $response = $this->client->post(
                $this->paymobBaseUrl . 'auth/tokens',
                [
                    'json' => [
                        'api_key' => $this->apiKey,
                    ],
                    'headers' => [
                        'Accept' => 'application/json',
                    ],
                ]
            );

            $responseBody = json_decode(
                $response->getBody()->getContents(),
                true
            );

            if (
                !is_array($responseBody) ||
                empty($responseBody['token'])
            ) {
                Log::error(
                    'Paymob authentication returned an invalid response.'
                );

                return null;
            }

            return $responseBody['token'];
        } catch (Throwable $e) {
            Log::error('Paymob authentication failed.', [
                'exception' => get_class($e),
            ]);

            return null;
        }
    }

    /**
     * Create a Paymob order.
     */
    public function createOrder(
        string $authToken,
        array $orderPayload
    ): ?string {
        if (
            empty($authToken) ||
            empty($this->paymobBaseUrl)
        ) {
            Log::error(
                'Paymob order creation failed due to missing configuration.'
            );

            return null;
        }

        if (
            !isset($orderPayload['items']) ||
            !is_array($orderPayload['items'])
        ) {
            $orderPayload['items'] = [];
        }

        /*
         * Always use the authentication token supplied to this method.
         */
        $orderPayload['auth_token'] = $authToken;

        try {
            $response = $this->client->post(
                $this->paymobBaseUrl . 'ecommerce/orders',
                [
                    'json' => $orderPayload,
                    'headers' => [
                        'Accept' => 'application/json',
                    ],
                ]
            );

            $responseBody = json_decode(
                $response->getBody()->getContents(),
                true
            );

            if (
                !is_array($responseBody) ||
                empty($responseBody['id'])
            ) {
                Log::error(
                    'Paymob order creation returned an invalid response.',
                    [
                        'status_code' => $response->getStatusCode(),
                    ]
                );

                return null;
            }

            return (string) $responseBody['id'];
        } catch (Throwable $e) {
            Log::error('Paymob order creation failed.', [
                'exception' => get_class($e),
            ]);

            return null;
        }
    }

    /**
     * Generate a Paymob payment key.
     */
    public function generatePaymentKey(
        string $authToken,
        string $orderId,
        array $billingData,
        string $integrationId,
        int $amountCents
    ): ?string {
        if (
            empty($authToken) ||
            empty($orderId) ||
            empty($integrationId) ||
            $amountCents <= 0 ||
            empty($this->paymobBaseUrl)
        ) {
            Log::error(
                'Invalid data supplied for Paymob payment key generation.'
            );

            return null;
        }

        $payload = [
            'auth_token' => $authToken,
            'amount_cents' => $amountCents,
            'expiration' => 3600,
            'order_id' => $orderId,
            'currency' => 'EGP',
            'integration_id' => $integrationId,
            'billing_data' => $billingData,
        ];

        try {
            $response = $this->client->post(
                $this->paymobBaseUrl . 'acceptance/payment_keys',
                [
                    'json' => $payload,
                    'headers' => [
                        'Accept' => 'application/json',
                    ],
                ]
            );

            $responseBody = json_decode(
                $response->getBody()->getContents(),
                true
            );

            if (
                !in_array($response->getStatusCode(), [200, 201], true) ||
                !is_array($responseBody) ||
                empty($responseBody['token'])
            ) {
                Log::error(
                    'Paymob payment key generation failed.',
                    [
                        'status_code' => $response->getStatusCode(),
                    ]
                );

                return null;
            }

            return $responseBody['token'];
        } catch (Throwable $e) {
            Log::error('Paymob payment key generation failed.', [
                'exception' => get_class($e),
            ]);

            return null;
        }
    }

    /**
     * Store a payment record.
     *
     * Raw card numbers, CVV, and payment tokens must never be stored.
     */
    public function storePayment(array $data): ?Payment
    {
        try {
            if (
                empty($data['user_id']) ||
                !isset($data['amount']) ||
                !is_numeric($data['amount']) ||
                (float) $data['amount'] <= 0
            ) {
                Log::warning(
                    'Payment storage rejected due to invalid required fields.'
                );

                return null;
            }

            $safeCardDetails = null;

            if (
                isset($data['card_details']) &&
                is_array($data['card_details'])
            ) {
                $safeCardDetails = array_filter([
                    'last_four' => isset(
                        $data['card_details']['last_four']
                    )
                        ? substr(
                            (string) $data['card_details']['last_four'],
                            -4
                        )
                        : null,

                    'card_holder_name' =>
                    $data['card_details']['card_holder_name'] ?? null,
                ], fn($value) => $value !== null);
            }

            /*
             * Store only selected non-sensitive response fields.
             */
            $safeResponse = null;

            if (
                isset($data['response']) &&
                is_array($data['response'])
            ) {
                $safeResponse = array_intersect_key(
                    $data['response'],
                    array_flip([
                        'success',
                        'id',
                        'txn_response_code',
                        'pending',
                        'currency',
                    ])
                );
            }

            $allowedStatuses = [
                'pending',
                'paid',
                'failed',
            ];

            $status = $data['status'] ?? 'pending';

            if (!in_array($status, $allowedStatuses, true)) {
                $status = 'pending';
            }

            $payment = Payment::create([
                'user_id' => $data['user_id'],
                'order_id' => $data['order_id'] ?? null,
                'payment_method' => $data['payment_method'] ?? 'unknown',
                'amount' => $data['amount'],
                'currency' => $data['currency'] ?? 'EGP',
                'payment_status' => $status,
                'transaction_id' => $data['transaction_id'] ?? null,
                'paymob_order_id' => $data['paymob_order_id'] ?? null,
                'paymob_transaction_id' =>
                $data['paymob_transaction_id'] ?? null,
                'wallet_number' => $data['wallet_number'] ?? null,
                'card_details' => $safeCardDetails,
                'payment_response' => $safeResponse,
            ]);

            Log::info('Payment record created.', [
                'payment_id' => $payment->id,
            ]);

            return $payment;
        } catch (Throwable $e) {
            Log::error('Payment record creation failed.', [
                'exception' => get_class($e),
            ]);

            return null;
        }
    }

    /**
     * Process Vodafone Cash payment.
     *
     * A redirect URL does not mean that payment has been completed.
     */
    public function processWalletPayment(
        string $paymentKey,
        string $walletNumber
    ): ?array {
        if (
            empty($paymentKey) ||
            empty($walletNumber) ||
            empty($this->paymobBaseUrl)
        ) {
            return [
                'success' => false,
                'message' => 'Invalid wallet payment data.',
            ];
        }

        $payload = [
            'source' => [
                'identifier' => $walletNumber,
                'subtype' => 'WALLET',
            ],
            'payment_token' => $paymentKey,
        ];

        try {
            $response = $this->client->post(
                $this->paymobBaseUrl . 'acceptance/payments/pay',
                [
                    'json' => $payload,
                    'headers' => [
                        'Accept' => 'application/json',
                    ],
                ]
            );

            $responseBody = json_decode(
                $response->getBody()->getContents(),
                true
            );

            if (!is_array($responseBody)) {
                Log::error(
                    'Paymob wallet payment returned an invalid response.'
                );

                return [
                    'success' => false,
                    'message' => 'Invalid payment response.',
                ];
            }

            /*
             * Support both response structures without logging
             * the full response or payment token.
             */
            $redirectUrl = $responseBody['data']['redirect_url']
                ?? $responseBody['redirect_url']
                ?? null;

            if (
                in_array($response->getStatusCode(), [200, 201], true) &&
                !empty($redirectUrl)
            ) {
                return [
                    'success' => true,
                    'message' => 'Please complete the payment using the provided link.',
                    'data' => [
                        'redirect_url' => $redirectUrl,
                    ],
                ];
            }

            Log::warning(
                'Paymob wallet payment was not initiated successfully.',
                [
                    'status_code' => $response->getStatusCode(),
                ]
            );

            return [
                'success' => false,
                'message' => 'Wallet payment could not be initiated.',
            ];
        } catch (Throwable $e) {
            Log::error('Paymob wallet payment request failed.', [
                'exception' => get_class($e),
            ]);

            return [
                'success' => false,
                'message' => 'An error occurred while processing the wallet payment.',
            ];
        }
    }

    /**
     * Generate a hosted card payment link.
     *
     * Card information is entered only on Paymob's hosted checkout page.
     */
    public function generateCardPaymentLink(
        string $authToken,
        string $orderId,
        array $billingData,
        int $amountCents
    ): ?array {
        $integrationId = config(
            'services.paymob.card_payment_integration_id'
        );

        $iframeId = config('services.paymob.card_iframe_id');

        $iframeBaseUrl = config(
            'services.paymob.iframe_base_url'
        );

        if (
            empty($integrationId) ||
            empty($iframeId) ||
            empty($iframeBaseUrl)
        ) {
            Log::error(
                'Paymob card checkout configuration is incomplete.'
            );

            return null;
        }

        $paymentKey = $this->generatePaymentKey(
            $authToken,
            $orderId,
            $billingData,
            (string) $integrationId,
            $amountCents
        );

        if (!$paymentKey) {
            return null;
        }

        $paymentUrl = rtrim($iframeBaseUrl, '/') .
            '/' . $iframeId .
            '?payment_token=' . urlencode($paymentKey);

        return [
            'payment_url' => $paymentUrl,
        ];
    }

    /**
     * Direct card processing is disabled.
     *
     * Use Paymob hosted checkout instead.
     * Never collect or transmit raw card numbers or CVV.
     */
    public function processCardPayment(
        string $authToken,
        string $paymentKey,
        array $cardDetails,
        Order $order
    ): ?array {
        Log::warning(
            'Direct card processing is disabled. Use Paymob hosted checkout.'
        );

        return [
            'success' => false,
            'message' => 'Direct card processing is disabled. Use hosted checkout.',
        ];
    }

    /**
     * Build Paymob billing data from a user.
     */
    public function getBillingData(User $user): array
    {
        return [
            'first_name' => $user->first_name ?: 'Customer',
            'last_name' => $user->last_name ?: 'User',
            'email' => $user->email ?: 'NA',
            'phone_number' => $user->phone ?: 'NA',
            'street' => $user->address ?: 'NA',
            'building' => '1',
            'floor' => '1',
            'apartment' => '1',
            'city' => $user->city ?: 'Cairo',
            'country' => 'EGY',
            'postal_code' => $user->postal_code ?: '00000',
        ];
    }

    /**
     * Process a Paymob withdrawal.
     *
     * The existing withdrawal API contract is preserved.
     */
    public function processWithdrawal(
        $paymobUserId,
        $amount,
        $method,
        $walletNumber = null
    ): array {
        if (
            empty($paymobUserId) ||
            !is_numeric($amount) ||
            (float) $amount <= 0
        ) {
            return [
                'success' => false,
                'message' => 'Invalid withdrawal data.',
            ];
        }

        try {
            $authToken = $this->authenticate();

            if (!$authToken) {
                return [
                    'success' => false,
                    'message' => 'Payment provider authentication failed.',
                ];
            }

            $payload = [
                'auth_token' => $authToken,
                'user_id' => $paymobUserId,
                'amount' => (int) round((float) $amount * 100),
                'disbursement_method' => $method,
            ];

            if ($method === 'vodafone_cash') {
                if (empty($walletNumber)) {
                    return [
                        'success' => false,
                        'message' => 'Wallet number is required.',
                    ];
                }

                $payload['wallet_number'] = $walletNumber;
            }

            $response = $this->client->post(
                $this->paymobBaseUrl . 'disbursements',
                [
                    'json' => $payload,
                    'headers' => [
                        'Accept' => 'application/json',
                    ],
                ]
            );

            $responseBody = json_decode(
                $response->getBody()->getContents(),
                true
            );

            if (
                is_array($responseBody) &&
                !empty($responseBody['id'])
            ) {
                return [
                    'success' => true,
                    'transaction_id' => $responseBody['id'],
                ];
            }

            Log::warning(
                'Paymob withdrawal returned an unsuccessful response.',
                [
                    'status_code' => $response->getStatusCode(),
                ]
            );

            return [
                'success' => false,
                'message' => 'Withdrawal could not be completed.',
            ];
        } catch (Throwable $e) {
            Log::error('Paymob withdrawal request failed.', [
                'exception' => get_class($e),
            ]);

            return [
                'success' => false,
                'message' => 'An error occurred while processing the withdrawal.',
            ];
        }
    }

    /**
     * Verify Paymob Transaction Processed Callback HMAC.
     *
     * The fields must be concatenated in Paymob's exact documented order.
     */
    public function verifyCallbackSignature(array $data): bool
    {
        $obj = $data['obj'] ?? null;
        $signature = $data['hmac'] ?? null;
        $secret = config('services.paymob.hmac_secret');

        if (
            !is_array($obj) ||
            empty($signature) ||
            empty($secret)
        ) {
            return false;
        }

        /*
         * Exact field order required by Paymob Transaction HMAC.
         */
        $fields = [
            'amount_cents',
            'created_at',
            'currency',
            'error_occured',
            'has_parent_transaction',
            'id',
            'integration_id',
            'is_3d_secure',
            'is_auth',
            'is_capture',
            'is_refunded',
            'is_standalone_payment',
            'is_voided',
            'order.id',
            'owner',
            'pending',
            'source_data.pan',
            'source_data.sub_type',
            'source_data.type',
            'success',
        ];

        $concatenated = '';

        foreach ($fields as $field) {
            $value = data_get($obj, $field);

            if ($value === null) {
                $value = '';
            } elseif (is_bool($value)) {
                $value = $value ? 'true' : 'false';
            } else {
                $value = (string) $value;
            }

            $concatenated .= $value;
        }

        $expectedSignature = hash_hmac(
            'sha512',
            $concatenated,
            $secret
        );

        return hash_equals(
            strtolower($expectedSignature),
            strtolower(trim((string) $signature))
        );
    }

    /**
     * Handle a successful transaction.
     *
     * Call this only after verifying the Paymob callback.
     * The supplied order ID is the Paymob order ID.
     */
    public function handlePaymentSuccess(array $data): void
    {
        $paymobOrderId = data_get($data, 'order.id');
        $transactionId = $data['id'] ?? null;
        $amountCents = $data['amount_cents'] ?? null;
        $currency = $data['currency'] ?? null;

        if (
            empty($paymobOrderId) ||
            empty($transactionId) ||
            !is_numeric($amountCents)
        ) {
            Log::warning(
                'Paymob success callback is missing required identifiers.'
            );

            return;
        }

        try {
            DB::transaction(function () use (
                $paymobOrderId,
                $transactionId,
                $amountCents,
                $currency
            ) {
                $payment = Payment::where(
                    'paymob_order_id',
                    $paymobOrderId
                )
                    ->lockForUpdate()
                    ->first();

                if (!$payment) {
                    Log::warning(
                        'No local payment found for Paymob order.',
                        [
                            'paymob_order_id' => $paymobOrderId,
                        ]
                    );

                    return;
                }

                $expectedAmountCents = (int) round(
                    (float) $payment->amount * 100
                );

                if (
                    (int) $amountCents !== $expectedAmountCents ||
                    strtoupper((string) $currency) !==
                    strtoupper((string) $payment->currency)
                ) {
                    Log::warning(
                        'Paymob success callback amount mismatch.',
                        [
                            'payment_id' => $payment->id,
                        ]
                    );

                    return;
                }

                if ($payment->payment_status === 'paid') {
                    return;
                }

                $payment->update([
                    'transaction_id' => (string) $transactionId,
                    'paymob_transaction_id' => (string) $transactionId,
                    'payment_status' => 'paid',
                ]);
            });
        } catch (Throwable $e) {
            Log::error(
                'Failed to process successful Paymob callback.',
                [
                    'paymob_order_id' => $paymobOrderId,
                    'exception' => get_class($e),
                ]
            );
        }
    }

    /**
     * Handle a failed transaction.
     *
     * Call this only after verifying the Paymob callback.
     */
    public function handlePaymentFailure(array $data): void
    {
        $paymobOrderId = data_get($data, 'order.id');
        $transactionId = $data['id'] ?? null;
        $amountCents = $data['amount_cents'] ?? null;
        $currency = $data['currency'] ?? null;

        if (
            empty($paymobOrderId) ||
            !is_numeric($amountCents)
        ) {
            Log::warning(
                'Paymob failure callback is missing required information.'
            );

            return;
        }

        try {
            DB::transaction(function () use (
                $paymobOrderId,
                $transactionId,
                $amountCents,
                $currency
            ) {
                $payment = Payment::where(
                    'paymob_order_id',
                    $paymobOrderId
                )
                    ->lockForUpdate()
                    ->first();

                if (!$payment) {
                    Log::warning(
                        'No local payment found for failed Paymob order.',
                        [
                            'paymob_order_id' => $paymobOrderId,
                        ]
                    );

                    return;
                }

                $expectedAmountCents = (int) round(
                    (float) $payment->amount * 100
                );

                if (
                    (int) $amountCents !== $expectedAmountCents ||
                    strtoupper((string) $currency) !==
                    strtoupper((string) $payment->currency)
                ) {
                    Log::warning(
                        'Paymob failure callback amount mismatch.',
                        [
                            'payment_id' => $payment->id,
                        ]
                    );

                    return;
                }

                if ($payment->payment_status === 'paid') {
                    return;
                }

                $payment->update([
                    'transaction_id' => $transactionId
                        ? (string) $transactionId
                        : $payment->transaction_id,

                    'paymob_transaction_id' => $transactionId
                        ? (string) $transactionId
                        : $payment->paymob_transaction_id,

                    'payment_status' => 'failed',
                ]);
            });
        } catch (Throwable $e) {
            Log::error(
                'Failed to process failed Paymob callback.',
                [
                    'paymob_order_id' => $paymobOrderId,
                    'exception' => get_class($e),
                ]
            );
        }
    }
}
