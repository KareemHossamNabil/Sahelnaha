<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Services\PaymobService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

class PaymentController extends Controller
{
    protected PaymobService $paymobService;

    public function __construct(PaymobService $paymobService)
    {
        $this->paymobService = $paymobService;
    }

    /**
     * Create a payment for an existing order.
     *
     * The payment amount is calculated from the order items.
     * The client is never trusted to provide the payment amount.
     */
    public function createPaymobPayment(Request $request)
    {
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Authentication is required.',
            ], 401);
        }

        $rateLimitKey = 'payment:' . $user->id;

        if (RateLimiter::tooManyAttempts($rateLimitKey, 10)) {
            return response()->json([
                'success' => false,
                'message' => 'Too many payment attempts. Please try again later.',
            ], 429);
        }

        RateLimiter::hit($rateLimitKey, 60);

        $validated = $request->validate([
            'order_id' => 'required|integer|min:1',
            'payment_method' => 'required|string|in:card,vodafone cash,vodafone_cash',
            'wallet_number' => 'required_if:payment_method,vodafone cash,vodafone_cash|nullable|string|max:20',
        ]);

        $paymentMethod = in_array(
            $validated['payment_method'],
            ['vodafone cash', 'vodafone_cash'],
            true
        ) ? 'vodafone_cash' : 'card';

        try {
            /*
             * Lock the order while checking its payment state.
             * This reduces the chance of creating simultaneous payments
             * for the same order.
             */
            $result = DB::transaction(function () use (
                $user,
                $validated,
                $paymentMethod
            ) {
                $order = Order::where('id', $validated['order_id'])
                    ->where('user_id', $user->id)
                    ->lockForUpdate()
                    ->first();

                if (!$order) {
                    return ['error' => 'not_found'];
                }

                $items = OrderItem::where('order_id', $order->id)
                    ->lockForUpdate()
                    ->get();

                if ($items->isEmpty()) {
                    return ['error' => 'empty_order'];
                }

                /*
                 * Calculate in cents to avoid floating-point rounding
                 * differences between the local amount and Paymob items.
                 */
                $amountCents = 0;

                foreach ($items as $item) {
                    if (
                        !is_numeric($item->price) ||
                        !is_numeric($item->quantity) ||
                        (float) $item->price < 0 ||
                        (float) $item->quantity <= 0 ||
                        floor((float) $item->quantity) != (float) $item->quantity
                    ) {
                        return ['error' => 'invalid_items'];
                    }

                    $unitPriceCents = (int) round(
                        (float) $item->price * 100
                    );

                    $quantity = (int) $item->quantity;

                    $amountCents += $unitPriceCents * $quantity;
                }

                if ($amountCents <= 0) {
                    return ['error' => 'invalid_amount'];
                }

                $existingPaidPayment = Payment::where('order_id', $order->id)
                    ->where('payment_status', 'paid')
                    ->exists();

                if ($existingPaidPayment) {
                    return ['error' => 'already_paid'];
                }

                $existingPendingPayment = Payment::where('order_id', $order->id)
                    ->where('payment_status', 'pending')
                    ->exists();

                if ($existingPendingPayment) {
                    return ['error' => 'pending_payment'];
                }

                $totalAmount = $amountCents / 100;

                $payment = Payment::create([
                    'user_id' => $user->id,
                    'order_id' => $order->id,
                    'payment_method' => $paymentMethod,
                    'amount' => $totalAmount,
                    'currency' => 'EGP',
                    'payment_status' => 'pending',
                    'wallet_number' => $paymentMethod === 'vodafone_cash'
                        ? $validated['wallet_number']
                        : null,
                ]);

                return [
                    'payment' => $payment,
                    'items' => $items,
                    'amount_cents' => $amountCents,
                ];
            });

            if (isset($result['error'])) {
                $errors = [
                    'not_found' => [
                        'status' => 404,
                        'message' => 'Order not found.',
                    ],
                    'empty_order' => [
                        'status' => 422,
                        'message' => 'This order has no payable items.',
                    ],
                    'invalid_items' => [
                        'status' => 422,
                        'message' => 'Invalid order item data.',
                    ],
                    'invalid_amount' => [
                        'status' => 422,
                        'message' => 'The order amount must be greater than zero.',
                    ],
                    'already_paid' => [
                        'status' => 409,
                        'message' => 'This order has already been paid.',
                    ],
                    'pending_payment' => [
                        'status' => 409,
                        'message' => 'A payment attempt is already pending for this order.',
                    ],
                ];

                $error = $errors[$result['error']];

                return response()->json([
                    'success' => false,
                    'message' => $error['message'],
                ], $error['status']);
            }

            /** @var Payment $payment */
            $payment = $result['payment'];

            $items = $result['items'];
            $amountCents = $result['amount_cents'];

            $authToken = $this->paymobService->authenticate();

            if (!$authToken) {
                $payment->update([
                    'payment_status' => 'failed',
                ]);

                return response()->json([
                    'success' => false,
                    'message' => 'Payment provider authentication failed.',
                ], 502);
            }

            $paymobOrderPayload = [
                'auth_token' => $authToken,
                'delivery_needed' => false,
                'amount_cents' => $amountCents,
                'currency' => 'EGP',
                'items' => $this->getOrderItems($items),
            ];

            $paymobOrderId = $this->paymobService->createOrder(
                $authToken,
                $paymobOrderPayload
            );

            if (!$paymobOrderId) {
                $payment->update([
                    'payment_status' => 'failed',
                ]);

                return response()->json([
                    'success' => false,
                    'message' => 'Failed to create payment order.',
                ], 502);
            }

            $payment->update([
                'paymob_order_id' => $paymobOrderId,
            ]);

            $billingData = $this->paymobService->getBillingData($user);

            /*
             * Card payments use Paymob hosted checkout.
             * Card numbers and CVV must never be sent to this application.
             */
            if ($paymentMethod === 'card') {
                $paymentLink = $this->paymobService->generateCardPaymentLink(
                    $authToken,
                    $paymobOrderId,
                    $billingData,
                    $amountCents
                );

                if (
                    !$paymentLink ||
                    empty($paymentLink['payment_url'])
                ) {
                    $payment->update([
                        'payment_status' => 'failed',
                    ]);

                    return response()->json([
                        'success' => false,
                        'message' => 'Failed to generate hosted payment link.',
                    ], 502);
                }

                return response()->json([
                    'success' => true,
                    'requires_redirect' => true,
                    'redirect_url' => $paymentLink['payment_url'],
                    'paymob_order_id' => $paymobOrderId,
                    'payment_status' => 'pending',
                    'message' => 'Complete your payment using the hosted checkout page.',
                ]);
            }

            $integrationId = config(
                'services.paymob.vodafone_cash_integration_id'
            );

            if (empty($integrationId)) {
                $payment->update([
                    'payment_status' => 'failed',
                ]);

                return response()->json([
                    'success' => false,
                    'message' => 'Vodafone Cash integration is not configured.',
                ], 500);
            }

            $paymentKey = $this->paymobService->generatePaymentKey(
                $authToken,
                $paymobOrderId,
                $billingData,
                (string) $integrationId,
                $amountCents
            );

            if (!$paymentKey) {
                $payment->update([
                    'payment_status' => 'failed',
                ]);

                return response()->json([
                    'success' => false,
                    'message' => 'Failed to generate wallet payment key.',
                ], 502);
            }

            $walletResponse = $this->paymobService->processWalletPayment(
                $paymentKey,
                $validated['wallet_number']
            );

            $redirectUrl = data_get(
                $walletResponse,
                'data.redirect_url'
            );

            if (
                empty($walletResponse['success']) ||
                empty($redirectUrl)
            ) {
                $payment->update([
                    'payment_status' => 'failed',
                ]);

                return response()->json([
                    'success' => false,
                    'message' => $walletResponse['message']
                        ?? 'Wallet payment could not be initiated.',
                ], 502);
            }

            /*
             * Do not mark the payment as paid here.
             * Only the verified Paymob callback can confirm payment.
             */
            return response()->json([
                'success' => true,
                'requires_redirect' => true,
                'redirect_url' => $redirectUrl,
                'paymob_order_id' => $paymobOrderId,
                'payment_status' => 'pending',
                'message' => 'Complete your Vodafone Cash payment using the provided link.',
            ]);
        } catch (Throwable $e) {
            Log::error('Payment creation failed.', [
                'user_id' => $user->id,
                'exception' => get_class($e),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'An unexpected error occurred while creating the payment.',
            ], 500);
        }
    }

    /**
     * Build Paymob items from existing OrderItems.
     */
    private function getOrderItems($items): array
    {
        return $items->map(function ($item) {
            return [
                'name' => $item->name
                    ?: ($item->service_id ? 'Service' : 'Product'),
                'amount_cents' => (int) round(
                    (float) $item->price * 100
                ),
                'quantity' => (int) $item->quantity,
            ];
        })->values()->all();
    }

    /**
     * Check payment status.
     * A user can only access their own payment.
     */
    public function checkPaymentStatus(Request $request)
    {
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Authentication is required.',
            ], 401);
        }

        $validated = $request->validate([
            'order_id' => 'required|string|max:100',
        ]);

        $payment = Payment::where(
            'paymob_order_id',
            $validated['order_id']
        )
            ->where('user_id', $user->id)
            ->first();

        if (!$payment) {
            return response()->json([
                'success' => false,
                'message' => 'Payment not found.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'payment_status' => $payment->payment_status,
            'transaction_id' => $payment->transaction_id,
            'message' => match ($payment->payment_status) {
                'paid' => 'Payment completed successfully.',
                'failed' => 'Payment failed.',
                default => 'Payment is still pending.',
            },
        ]);
    }

    /**
     * Handle Paymob Transaction Processed callbacks.
     *
     * This endpoint must remain public.
     * The HMAC signature is mandatory.
     */
    public function handlePaymobCallback(Request $request)
    {
        $data = $request->all();

        $data['hmac'] = $request->query('hmac')
            ?? $request->input('hmac')
            ?? ($data['hmac'] ?? null);

        if (!$this->paymobService->verifyCallbackSignature($data)) {
            Log::warning('Paymob callback signature verification failed.');

            return response()->json([
                'success' => false,
                'message' => 'Invalid callback signature.',
            ], 400);
        }

        $transaction = $data['obj'] ?? null;

        if (!is_array($transaction)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid callback payload.',
            ], 400);
        }

        $paymobOrderId = data_get($transaction, 'order.id');
        $transactionId = $transaction['id'] ?? null;
        $amountCents = $transaction['amount_cents'] ?? null;
        $currency = $transaction['currency'] ?? null;

        if (
            empty($paymobOrderId) ||
            empty($transactionId) ||
            !is_numeric($amountCents)
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Missing transaction information.',
            ], 400);
        }

        try {
            $result = DB::transaction(function () use (
                $paymobOrderId,
                $transactionId,
                $amountCents,
                $currency,
                $transaction
            ) {
                $payment = Payment::where(
                    'paymob_order_id',
                    $paymobOrderId
                )
                    ->lockForUpdate()
                    ->first();

                if (!$payment) {
                    return 'not_found';
                }

                /*
                 * A successful payment is final.
                 * Repeated callbacks must not alter it.
                 */
                if ($payment->payment_status === 'paid') {
                    return 'already_paid';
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
                        'Paymob callback amount or currency mismatch.',
                        ['payment_id' => $payment->id]
                    );

                    return 'mismatch';
                }

                /*
                 * Pending means Paymob has not sent a final result yet.
                 */
                if (($transaction['pending'] ?? false) === true) {
                    return 'pending';
                }

                $isSuccessful =
                    ($transaction['success'] ?? false) === true &&
                    ($transaction['error_occured'] ?? true) === false;

                $safeResponse = [
                    'success' => $transaction['success'] ?? false,
                    'pending' => $transaction['pending'] ?? false,
                    'currency' => $currency,
                    'transaction_id' => (string) $transactionId,
                ];

                $payment->update([
                    'transaction_id' => (string) $transactionId,
                    'paymob_transaction_id' => (string) $transactionId,
                    'payment_status' => $isSuccessful ? 'paid' : 'failed',
                    'payment_response' => $safeResponse,
                ]);

                return $isSuccessful ? 'paid' : 'failed';
            });

            if ($result === 'not_found') {
                return response()->json([
                    'success' => false,
                    'message' => 'Payment record not found.',
                ], 404);
            }

            if ($result === 'mismatch') {
                return response()->json([
                    'success' => false,
                    'message' => 'Payment amount or currency mismatch.',
                ], 400);
            }

            if ($result === 'pending') {
                return response()->json([
                    'success' => true,
                    'payment_status' => 'pending',
                ]);
            }

            return response()->json([
                'success' => true,
                'payment_status' => $result === 'already_paid'
                    ? 'paid'
                    : $result,
                'transaction_id' => (string) $transactionId,
            ]);
        } catch (Throwable $e) {
            Log::error('Paymob callback processing failed.', [
                'paymob_order_id' => $paymobOrderId,
                'exception' => get_class($e),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Callback processing failed.',
            ], 500);
        }
    }
}
