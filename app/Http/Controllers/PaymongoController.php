<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class PaymongoController extends Controller
{
    private $secretKey;
    private $publicKey;
    private $baseUrl;

   public function __construct()
{
    // Get API keys from environment (not hard-coded)
    $this->secretKey = env('PAYMONGO_SECRET_KEY');
    $this->publicKey = env('PAYMONGO_PUBLIC_KEY');
    $this->baseUrl = env('PAYMONGO_API_BASE_URL', 'https://api.paymongo.com/v1');
}


    /**
     * Create checkout session
     */
    public function createCheckoutSession(Request $request)
    {
        try {
            $user = auth()->user();
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'User not authenticated'
                ], 401);
            }

            Log::info('Creating Paymongo checkout session', [
                'user_id' => $user->userID,
                'amount' => $request->amount,
                'order_id' => $request->order_id
            ]);

            $validator = Validator::make($request->all(), [
                'amount' => 'required|numeric|min:1',
                'order_id' => 'required|string',
                'items' => 'required|array',
                'metadata' => 'nullable|array'
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }

            $amount = $request->amount; // Amount in cents
            $orderId = $request->order_id;
            $items = $request->items;

            // For demo purposes in development
            if (app()->environment('local') || config('paymongo.environment', 'sandbox') === 'sandbox') {
                Log::info('Using demo Paymongo session for development');
                return $this->createDemoSession($amount, $orderId, $items, $request->metadata);
            }

            // Create payment intent with real Paymongo API
            $paymentIntentResponse = Http::withBasicAuth($this->secretKey, '')
                ->withHeaders([
                    'Content-Type' => 'application/json',
                ])
                ->post($this->baseUrl . '/payment_intents', [
                    'data' => [
                        'attributes' => [
                            'amount' => $amount,
                            'payment_method_allowed' => ['card', 'gcash', 'grab_pay'],
                            'payment_method_options' => [
                                'card' => [
                                    'request_three_d_secure' => 'automatic'
                                ]
                            ],
                            'currency' => 'PHP',
                            'description' => 'CAPD Medical Supplies Order #' . $orderId,
                            'metadata' => array_merge($request->metadata ?? [], [
                                'order_id' => $orderId,
                                'user_id' => $user->userID,
                                'items' => json_encode($items)
                            ])
                        ]
                    ]
                ]);

            if (!$paymentIntentResponse->successful()) {
                Log::error('Paymongo payment intent failed', [
                    'response' => $paymentIntentResponse->body(),
                    'status' => $paymentIntentResponse->status()
                ]);
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to create payment intent: ' . $paymentIntentResponse->body()
                ], 500);
            }

            $paymentIntent = $paymentIntentResponse->json();
            $paymentIntentId = $paymentIntent['data']['id'];

            Log::info('Paymongo payment intent created', [
                'payment_intent_id' => $paymentIntentId,
                'status' => $paymentIntent['data']['attributes']['status']
            ]);

            return response()->json([
                'success' => true,
                'client_key' => $paymentIntent['data']['attributes']['client_key'],
                'payment_intent_id' => $paymentIntentId,
                'amount' => $amount,
                'currency' => 'PHP',
                'status' => $paymentIntent['data']['attributes']['status'],
                'message' => 'Payment session created successfully'
            ]);

        } catch (\Exception $e) {
            Log::error('Paymongo session creation failed: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Payment session creation failed: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Create demo session for development
     */
    private function createDemoSession($amount, $orderId, $items, $metadata = null)
    {
        Log::info('Creating demo payment session', [
            'amount' => $amount,
            'order_id' => $orderId,
            'items_count' => count($items)
        ]);

        return response()->json([
            'success' => true,
            'client_key' => 'demo_client_key_' . uniqid(),
            'payment_intent_id' => 'demo_pi_' . $orderId,
            'amount' => $amount,
            'currency' => 'PHP',
            'status' => 'awaiting_payment_method',
            'message' => 'Development mode: Using simulated Paymongo payment'
        ]);
    }

    /**
     * Verify payment status
     */
    public function verifyPayment(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'payment_intent_id' => 'required|string',
                'amount' => 'required|numeric'
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }

            $paymentIntentId = $request->payment_intent_id;
            $amount = $request->amount;

            Log::info('Verifying payment', [
                'payment_intent_id' => $paymentIntentId,
                'amount' => $amount
            ]);

            // For demo payments
            if (str_starts_with($paymentIntentId, 'demo_')) {
                Log::info('Demo payment verified successfully');
                return response()->json([
                    'success' => true,
                    'status' => 'succeeded',
                    'amount' => $amount,
                    'currency' => 'PHP',
                    'payment_intent_id' => $paymentIntentId
                ]);
            }

            // Real Paymongo verification
            $response = Http::withBasicAuth($this->secretKey, '')
                ->withHeaders([
                    'Content-Type' => 'application/json',
                ])
                ->get($this->baseUrl . "/payment_intents/{$paymentIntentId}");

            if (!$response->successful()) {
                Log::error('Paymongo verification failed', [
                    'status' => $response->status(),
                    'response' => $response->body()
                ]);
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to verify payment'
                ], 500);
            }

            $paymentIntent = $response->json();
            $status = $paymentIntent['data']['attributes']['status'];

            Log::info('Paymongo payment status', [
                'payment_intent_id' => $paymentIntentId,
                'status' => $status
            ]);

            return response()->json([
                'success' => true,
                'status' => $status,
                'amount' => $paymentIntent['data']['attributes']['amount'],
                'currency' => $paymentIntent['data']['attributes']['currency'],
                'payment_intent_id' => $paymentIntentId
            ]);

        } catch (\Exception $e) {
            Log::error('Payment verification failed: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Payment verification failed: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Process payment directly
     */
    public function processPayment(Request $request)
    {
        try {
            $user = auth()->user();
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'User not authenticated'
                ], 401);
            }

            $validator = Validator::make($request->all(), [
                'order_id' => 'required',
                'amount' => 'required|numeric|min:0',
                'payment_method' => 'required|string|in:card,gcash,paymaya',
                'description' => 'required|string|max:255'
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }

            DB::beginTransaction();

            // Verify order belongs to user
            $order = DB::table('orders')
                ->where('orderID', $request->order_id)
                ->where('userID', $user->userID)
                ->first();

            if (!$order) {
                Log::error('Order not found', ['order_id' => $request->order_id, 'user_id' => $user->userID]);
                return response()->json([
                    'success' => false,
                    'message' => 'Order not found or access denied'
                ], 404);
            }

            // Generate payment reference
            $paymentReference = 'PMO-' . strtoupper(uniqid());
            
            // Update payment record
            $paymentUpdated = DB::table('payments')
                ->where('orderID', $request->order_id)
                ->update([
                    'payment_method' => $request->payment_method,
                    'payment_reference' => $paymentReference,
                    'status' => 'paid',
                    'payment_date' => now(),
                    'updated_at' => now()
                ]);

            if (!$paymentUpdated) {
                DB::rollBack();
                Log::error('Failed to update payment record', ['order_id' => $request->order_id]);
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to update payment record'
                ], 500);
            }

            // Update order status
            $orderUpdated = DB::table('orders')
                ->where('orderID', $request->order_id)
                ->update([
                    'payment_method' => $request->payment_method,
                    'payment_status' => 'paid',
                    'order_status' => 'confirmed',
                    'payment_reference' => $paymentReference,
                    'updated_at' => now()
                ]);

            if (!$orderUpdated) {
                DB::rollBack();
                Log::error('Failed to update order status', ['order_id' => $request->order_id]);
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to update order status'
                ], 500);
            }

            DB::commit();

            // Log successful payment
            Log::info('Payment processed successfully', [
                'order_id' => $request->order_id,
                'payment_method' => $request->payment_method,
                'amount' => $request->amount,
                'payment_reference' => $paymentReference
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Payment processed successfully',
                'data' => [
                    'payment_reference' => $paymentReference,
                    'status' => 'paid',
                    'amount' => $request->amount,
                    'payment_method' => $request->payment_method
                ]
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Payment processing failed: ' . $e->getMessage());
            
            return response()->json([
                'success' => false,
                'message' => 'Payment processing failed: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Handle webhook events from Paymongo
     */
    public function handleWebhook(Request $request)
    {
        try {
            $payload = $request->getContent();
            $signature = $request->header('Paymongo-Signature');
            
            Log::info('Paymongo webhook received', [
                'payload' => $payload,
                'signature' => $signature
            ]);

            // Verify webhook signature
            if (!$this->verifyWebhookSignature($payload, $signature)) {
                Log::error('Invalid webhook signature');
                return response()->json(['error' => 'Invalid signature'], 400);
            }

            $data = json_decode($payload, true);
            $eventType = $data['data']['attributes']['type'] ?? null;
            $attributes = $data['data']['attributes'] ?? [];

            Log::info('Processing webhook event', ['type' => $eventType]);

            switch ($eventType) {
                case 'payment.paid':
                    $this->handlePaymentSuccess($attributes);
                    break;
                case 'payment.failed':
                    $this->handlePaymentFailed($attributes);
                    break;
                default:
                    Log::info('Unhandled webhook event type: ' . $eventType);
            }

            return response()->json(['success' => true]);

        } catch (\Exception $e) {
            Log::error('Webhook processing failed: ' . $e->getMessage());
            return response()->json(['error' => 'Webhook processing failed'], 500);
        }
    }

    /**
     * Verify webhook signature
     */
    private function verifyWebhookSignature($payload, $signature)
    {
        // In development, skip signature verification
        if (app()->environment('local')) {
            return true;
        }

        $webhookSecret = config('paymongo.webhook_secret');
        if (!$webhookSecret) {
            Log::warning('Webhook secret not configured');
            return true;
        }

        $computedSignature = hash_hmac('sha256', $payload, $webhookSecret);
        
        return hash_equals($signature, $computedSignature);
    }

    /**
     * Handle successful payment
     */
    private function handlePaymentSuccess($attributes)
    {
        try {
            $paymentIntentId = $attributes['data']['id'] ?? null;
            $metadata = $attributes['data']['attributes']['metadata'] ?? [];

            $orderId = $metadata['order_id'] ?? null;
            if (!$orderId) {
                Log::error('No order ID in payment metadata');
                return;
            }

            DB::transaction(function () use ($orderId, $paymentIntentId) {
                // Update payment record
                DB::table('payments')
                    ->where('orderID', $orderId)
                    ->update([
                        'status' => 'paid',
                        'payment_reference' => $paymentIntentId,
                        'payment_date' => now(),
                        'updated_at' => now()
                    ]);

                // Update order status
                DB::table('orders')
                    ->where('orderID', $orderId)
                    ->update([
                        'payment_status' => 'paid',
                        'order_status' => 'confirmed',
                        'payment_reference' => $paymentIntentId,
                        'updated_at' => now()
                    ]);

                Log::info('Payment status updated to paid', [
                    'order_id' => $orderId,
                    'payment_intent_id' => $paymentIntentId
                ]);
            });

        } catch (\Exception $e) {
            Log::error('Failed to handle payment success: ' . $e->getMessage());
        }
    }

    /**
     * Handle failed payment
     */
    private function handlePaymentFailed($attributes)
    {
        try {
            $metadata = $attributes['data']['attributes']['metadata'] ?? [];
            $orderId = $metadata['order_id'] ?? null;

            if ($orderId) {
                DB::table('payments')
                    ->where('orderID', $orderId)
                    ->update([
                        'status' => 'failed',
                        'updated_at' => now()
                    ]);

                DB::table('orders')
                    ->where('orderID', $orderId)
                    ->update([
                        'payment_status' => 'failed',
                        'order_status' => 'cancelled',
                        'updated_at' => now()
                    ]);

                Log::info('Payment failed, order cancelled', ['order_id' => $orderId]);
            }
        } catch (\Exception $e) {
            Log::error('Failed to handle payment failure: ' . $e->getMessage());
        }
    }
}