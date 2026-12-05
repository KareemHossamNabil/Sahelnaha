
<?php

namespace App\Services;

use App\Models\TechnicianWallet;
use App\Models\TechPayment;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

class TechnicianWalletService
{
    /**
     * Get or create a technician wallet.
     */
    public function getWallet($technicianId)
    {
        return TechnicianWallet::firstOrCreate(
            ['tech_id' => $technicianId],
            ['balance' => 0]
        );
    }

    /**
     * Deposit money into a technician wallet.
     */
    public function deposit(
        $technicianId,
        $amount,
        $description,
        $meta
    ) {
        $amount = $this->validateAmount($amount);

        return DB::transaction(function () use (
            $technicianId,
            $amount,
            $description,
            $meta
        ) {
            $this->getWallet($technicianId);

            $wallet = TechnicianWallet::where(
                'tech_id',
                $technicianId
            )->lockForUpdate()->first();

            if (!$wallet) {
                throw new RuntimeException('Wallet not found.');
            }

            $payment = TechPayment::create([
                'tech_id' => $technicianId,
                'technician_wallet_id' => $wallet->id,
                'amount' => $amount,
                'type' => 'deposit',
                'description' => $description,
                'metadata' => json_encode(
                    $meta,
                    JSON_UNESCAPED_UNICODE
                ),
            ]);

            $wallet->balance = round(
                (float) $wallet->balance + $amount,
                2
            );

            $wallet->save();

            return $payment;
        });
    }

    /**
     * Request a withdrawal.
     *
     * The amount is deducted immediately and held while
     * the withdrawal is pending.
     */
    public function processWithdrawal(
        $technicianId,
        $amount,
        $method,
        $paymentDetails
    ) {
        $amount = $this->validateAmount($amount);

        return DB::transaction(function () use (
            $technicianId,
            $amount,
            $method,
            $paymentDetails
        ) {
            $wallet = TechnicianWallet::where(
                'tech_id',
                $technicianId
            )->lockForUpdate()->first();

            if (!$wallet) {
                throw new RuntimeException('Wallet not found.');
            }

            if ((float) $wallet->balance < $amount) {
                throw new RuntimeException('Insufficient balance.');
            }

            $reference = 'ref-' . bin2hex(random_bytes(16));

            $payment = TechPayment::create([
                'tech_id' => $technicianId,
                'technician_wallet_id' => $wallet->id,
                'amount' => $amount,
                'type' => 'withdrawal',
                'status' => 'pending',
                'description' => "Withdrawal via {$method}",
                'metadata' => json_encode(
                    $paymentDetails,
                    JSON_UNESCAPED_UNICODE
                ),
                'reference' => $reference,
            ]);

            $wallet->balance = round(
                (float) $wallet->balance - $amount,
                2
            );

            $wallet->save();

            return [
                'payment' => $payment,
                'payment_reference' => $reference,
            ];
        });
    }

    /**
     * Complete or fail a pending withdrawal.
     *
     * A failed withdrawal refunds the wallet exactly once.
     */
    public function completeWithdrawal($reference, $success)
    {
        return DB::transaction(function () use (
            $reference,
            $success
        ) {
            $payment = TechPayment::where(
                'reference',
                $reference
            )->lockForUpdate()->first();

            if (!$payment) {
                throw new RuntimeException('Payment not found.');
            }

            if ($payment->type !== 'withdrawal') {
                throw new RuntimeException(
                    'This transaction is not a withdrawal.'
                );
            }

            // Prevent duplicate completion and duplicate refunds.
            if ($payment->status !== 'pending') {
                return $payment;
            }

            if ($success) {
                $payment->status = 'completed';
                $payment->save();

                return $payment;
            }

            $wallet = TechnicianWallet::where(
                'id',
                $payment->technician_wallet_id
            )->lockForUpdate()->first();

            if (!$wallet) {
                throw new RuntimeException('Wallet not found.');
            }

            // Refund the amount because the withdrawal failed.
            $wallet->balance = round(
                (float) $wallet->balance + (float) $payment->amount,
                2
            );

            $wallet->save();

            $payment->status = 'failed';
            $payment->save();

            return $payment;
        });
    }

    /**
     * Get technician wallet balance.
     */
    public function getBalance($technicianId)
    {
        $wallet = TechnicianWallet::where(
            'tech_id',
            $technicianId
        )->first();

        if (!$wallet) {
            throw new RuntimeException('Wallet not found.');
        }

        return $wallet->balance;
    }

    /**
     * Get wallet transactions.
     */
    public function getTransactions($technicianId, $limit = 10)
    {
        $wallet = TechnicianWallet::where(
            'tech_id',
            $technicianId
        )->first();

        if (!$wallet) {
            throw new RuntimeException('Wallet not found.');
        }

        $limit = max(1, min((int) $limit, 100));

        return TechPayment::where(
            'technician_wallet_id',
            $wallet->id
        )
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    /**
     * Validate monetary amount.
     */
    private function validateAmount($amount): float
    {
        if (
            !is_numeric($amount) ||
            !is_finite((float) $amount) ||
            (float) $amount <= 0
        ) {
            throw new InvalidArgumentException(
                'Amount must be a valid positive number.'
            );
        }

        return round((float) $amount, 2);
    }
}
