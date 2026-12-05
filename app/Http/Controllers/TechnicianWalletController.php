
<?php

namespace App\Http\Controllers;

use App\Models\Technician;
use App\Services\TechnicianWalletService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Throwable;

class TechnicianWalletController extends Controller
{
    protected TechnicianWalletService $walletService;

    public function __construct(TechnicianWalletService $walletService)
    {
        $this->walletService = $walletService;
    }

    /**
     * Return the authenticated technician.
     * Wallet operations must never accept another technician's ID
     * from the request.
     */
    private function authenticatedTechnician(Request $request): ?Technician
    {
        $technician = $request->user();

        if (!$technician instanceof Technician) {
            return null;
        }

        return $technician;
    }

    public function requestWithdrawal(Request $request)
    {
        $technician = $this->authenticatedTechnician($request);

        if (!$technician) {
            return response()->json([
                'success' => false,
                'message' => 'يجب تسجيل الدخول بحساب فني.',
            ], 403);
        }

        $validator = Validator::make($request->all(), [
            'amount' => 'required|numeric|min:0.01',
            'method' => 'required|in:vodafone_cash,card',
            'payment_details' => 'required|array',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $result = $this->walletService->processWithdrawal(
                $technician->id,
                $request->input('amount'),
                $request->input('method'),
                $request->input('payment_details')
            );

            $payment = $result['payment'];

            return response()->json([
                'success' => true,
                'message' => 'Withdrawal request created successfully.',
                'transaction' => [
                    'id' => $payment->id,
                    'amount' => $payment->amount,
                    'type' => $payment->type,
                    'status' => $payment->status,
                    'reference' => $payment->reference,
                    'description' => $payment->description,
                    'metadata' => $payment->metadata,
                ],
                'payment_reference' => $result['payment_reference'],
            ], 201);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Unable to create withdrawal request.',
            ], 422);
        }
    }

    public function getBalance(Request $request)
    {
        $technician = $this->authenticatedTechnician($request);

        if (!$technician) {
            return response()->json([
                'success' => false,
                'message' => 'يجب تسجيل الدخول بحساب فني.',
            ], 403);
        }

        try {
            $balance = $this->walletService->getBalance($technician->id);

            return response()->json([
                'success' => true,
                'balance' => $balance,
            ]);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Unable to retrieve wallet balance.',
            ], 404);
        }
    }

    public function getTransactions(Request $request)
    {
        $technician = $this->authenticatedTechnician($request);

        if (!$technician) {
            return response()->json([
                'success' => false,
                'message' => 'يجب تسجيل الدخول بحساب فني.',
            ], 403);
        }

        $validator = Validator::make($request->all(), [
            'limit' => 'sometimes|integer|min:1|max:100',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $transactions = $this->walletService->getTransactions(
                $technician->id,
                $request->input('limit', 10)
            );

            return response()->json([
                'success' => true,
                'transactions' => $transactions,
            ]);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Unable to retrieve wallet transactions.',
            ], 404);
        }
    }
}
