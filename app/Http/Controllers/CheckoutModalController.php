<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Cart;
use App\Models\MedicalSupply;
use App\Models\Patient;
use App\Models\User;
use App\Models\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Mail;
use App\Mail\OrderConfirmation;
use App\Mail\PaymentConfirmation;
use App\Mail\OrderReserved;

class CheckoutModalController extends Controller
{
    private $paymongoSecretKey;
    private $paymongoPublicKey;

   public function __construct()
{
    $this->paymongoSecretKey = env('PAYMONGO_SECRET_KEY');
    $this->paymongoPublicKey = env('PAYMONGO_PUBLIC_KEY');
}

    /**
     * Get available pickup dates from user's schedule
     */
    public function getAvailablePickupDates(Request $request)
    {
        try {
            $user = Auth::user();
            
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'User not authenticated. Please log in again.'
                ], 401);
            }

            // Get patient associated with user
            $patient = Patient::where('userID', $user->userID)->first();
            
            if (!$patient) {
                return response()->json([
                    'success' => false,
                    'message' => 'Patient profile not found.'
                ], 404);
            }

            // Fetch upcoming schedules with appointment_date
            $schedules = Schedule::where('patient_id', $patient->patientID)
                ->where(function($query) {
                    $query->where('confirmation_status', 'confirmed')
                          ->orWhere('confirmation_status', 'pending');
                })
                ->whereNotNull('appointment_date')
                ->whereDate('appointment_date', '>=', now()->toDateString())
                ->orderBy('appointment_date', 'asc')
                ->get()
                ->map(function($schedule) {
                    return [
                        'date' => $schedule->appointment_date,
                        'display' => \Carbon\Carbon::parse($schedule->appointment_date)->format('F j, Y'),
                        'type' => 'scheduled_appointment',
                        'schedule_id' => $schedule->schedule_id
                    ];
                });

            // If no schedules found, provide default dates
            if ($schedules->isEmpty()) {
                $schedules = $this->getDefaultPickupDates();
            }

            return response()->json([
                'success' => true,
                'dates' => $schedules,
                'total_dates' => count($schedules)
            ]);

        } catch (\Exception $e) {
            Log::error('Error fetching pickup dates: ' . $e->getMessage(), [
                'user_id' => Auth::id()
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch pickup dates: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Generate default pickup dates when no schedules exist
     */
    private function getDefaultPickupDates()
    {
        $dates = [];
        $today = new \Carbon\Carbon();
        
        for ($i = 1; $i <= 3; $i++) {
            $date = $today->copy()->addMonths($i)->day(15);
            
            // Adjust if it's a weekend
            if ($date->isSunday()) {
                $date->addDay();
            } elseif ($date->isSaturday()) {
                $date->addDays(2);
            }
            
            $dates[] = [
                'date' => $date->toDateString(),
                'display' => $date->format('F j, Y'),
                'type' => 'regular_checkup',
                'schedule_id' => null
            ];
        }
        
        return $dates;
    }

    /**
     * Create a new order from checkout
     */
    public function createOrder(Request $request)
    {
        DB::beginTransaction();
        
        try {
            $user = Auth::user();
            
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'User not authenticated. Please log in again.'
                ], 401);
            }

            Log::info('Starting order creation', [
                'user_id' => $user->userID,
                'email' => $user->email
            ]);

            // Validate request
            $validator = Validator::make($request->all(), [
                'items' => 'required|array|min:1',
                'items.*.supplyID' => 'required|exists:medical_supplies,supplyID',
                'items.*.quantity' => 'required|integer|min:1',
                'items.*.unit_price' => 'required|numeric|min:0',
                'items.*.name' => 'required|string',
                'pickup_date' => 'required|date|after:today',
                'total_amount' => 'required|numeric|min:0',
                'subtotal' => 'required|numeric|min:0',
                'discount_amount' => 'required|numeric|min:0',
                'discount_percentage' => 'required|numeric|min:0|max:100',
                'payment_method' => 'required|in:card,reserve_only,gcash,online,cod',
                'payment_status' => 'required|in:pending,paid,failed,reserved',
                'payment_reference' => 'nullable|string'
            ]);

            if ($validator->fails()) {
                Log::warning('Order validation failed', [
                    'user_id' => $user->userID,
                    'errors' => $validator->errors()->toArray()
                ]);
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }

            // Get patient associated with user
            $patient = Patient::where('userID', $user->userID)->first();
            
            if (!$patient) {
                Log::warning('Patient not found for user', ['user_id' => $user->userID]);
                return response()->json([
                    'success' => false,
                    'message' => 'Patient profile not found. Please complete your patient profile.'
                ], 404);
            }

            // Verify pickup date exists in user's schedule
            $schedule = Schedule::where('patient_id', $patient->patientID)
                ->whereDate('appointment_date', $request->pickup_date)
                ->first();

            if (!$schedule) {
                Log::warning('Invalid pickup date - not in user schedule', [
                    'patient_id' => $patient->patientID,
                    'pickup_date' => $request->pickup_date
                ]);
                return response()->json([
                    'success' => false,
                    'message' => 'Selected pickup date is not in your appointment schedule. Please select a valid appointment date.'
                ], 400);
            }

            // Check stock availability first and lock records for update
            $medicalSupplies = [];
            foreach ($request->items as $item) {
                $medicalSupply = MedicalSupply::where('supplyID', $item['supplyID'])
                    ->where('status', 'active')
                    ->lockForUpdate()
                    ->first();

                if (!$medicalSupply) {
                    DB::rollBack();
                    Log::warning('Medical supply not found or inactive', [
                        'supply_id' => $item['supplyID'],
                        'user_id' => $user->userID
                    ]);
                    return response()->json([
                        'success' => false,
                        'message' => "Medical supply {$item['name']} not found or not available"
                    ], 404);
                }

                if ($medicalSupply->stock < $item['quantity']) {
                    DB::rollBack();
                    Log::warning('Insufficient stock', [
                        'supply_id' => $item['supplyID'],
                        'requested' => $item['quantity'],
                        'available' => $medicalSupply->stock
                    ]);
                    return response()->json([
                        'success' => false,
                        'message' => "Not enough stock for {$item['name']}. Available: {$medicalSupply->stock}, Requested: {$item['quantity']}"
                    ], 400);
                }

                $medicalSupplies[$item['supplyID']] = $medicalSupply;
            }

            // Map payment methods to database values
            $paymentMethod = $request->payment_method;
            $paymentStatus = $request->payment_status;

            // For reserve_only, set appropriate status
            if ($paymentMethod === 'reserve_only') {
                $paymentStatus = 'reserved';
                $orderStatus = 'reserved';
            } else {
                $paymentStatus = 'pending';
                $orderStatus = 'confirmed';
            }

            Log::info('Creating order with data:', [
                'userID' => $user->userID,
                'patientID' => $patient->patientID,
                'total_amount' => $request->total_amount,
                'payment_method' => $paymentMethod,
                'payment_status' => $paymentStatus,
                'order_status' => $orderStatus,
                'pickup_date' => $request->pickup_date
            ]);

            // Create the order
            $orderData = [
                'userID' => $user->userID,
                'patientID' => $patient->patientID,
                'total_amount' => $request->total_amount,
                'subtotal' => $request->subtotal,
                'discount_percentage' => $request->discount_percentage,
                'discount_amount' => $request->discount_amount,
                'payment_method' => $paymentMethod,
                'payment_status' => $paymentStatus,
                'order_status' => $orderStatus,
                'payment_reference' => $request->payment_reference,
                'order_date' => now(),
                'scheduled_pickup_date' => $request->pickup_date
            ];

            $order = Order::create($orderData);

            // Check if order was created successfully
            if (!$order || !$order->orderID) {
                DB::rollBack();
                Log::error('Order creation failed - orderID is null', [
                    'order' => $order,
                    'order_data' => $orderData
                ]);
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to create order. Please try again.'
                ], 500);
            }

            Log::info('Order created successfully', ['order_id' => $order->orderID]);

            // Create order items and update stock
            $orderItemsData = [];
            
            foreach ($request->items as $item) {
                $medicalSupply = $medicalSupplies[$item['supplyID']];
                
                // Create order item
                $orderItemsData[] = [
                    'orderID' => $order->orderID,
                    'supplyID' => $item['supplyID'],
                    'quantity' => $item['quantity'],
                    'unit_price' => $item['unit_price'],
                    'total_price' => $item['unit_price'] * $item['quantity']
                ];

                // Update medical supply stock - THIS IS THE KEY FIX
                $newStock = $medicalSupply->stock - $item['quantity'];
                
                $medicalSupply->update([
                    'stock' => max(0, $newStock)
                ]);

                Log::info('Medical supply stock updated', [
                    'supply_id' => $medicalSupply->supplyID,
                    'supply_name' => $medicalSupply->name,
                    'old_stock' => $medicalSupply->stock + $item['quantity'],
                    'new_stock' => $newStock,
                    'quantity_used' => $item['quantity']
                ]);
            }

            Log::info('Creating order items', [
                'order_id' => $order->orderID,
                'items_count' => count($orderItemsData)
            ]);

            // Create order items
            $orderItemsCreated = OrderItem::insert($orderItemsData);

            if (!$orderItemsCreated) {
                DB::rollBack();
                Log::error('Failed to create order items', [
                    'order_id' => $order->orderID,
                    'items_data' => $orderItemsData
                ]);
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to create order items. Please try again.'
                ], 500);
            }

            Log::info('Order items created successfully', ['order_id' => $order->orderID]);

            // Create payment record if payment was made immediately
            if ($paymentStatus === 'paid' && $paymentMethod !== 'reserve_only') {
                $paymentID = 'PAY-' . date('YmdHis') . strtoupper(substr(uniqid(), -6));
                
                Payment::create([
                    'paymentID' => $paymentID,
                    'orderID' => $order->orderID,
                    'amount' => $request->total_amount,
                    'payment_method' => $paymentMethod,
                    'payment_reference' => $request->payment_reference ?? $paymentID,
                    'status' => 'completed',
                    'payment_date' => now()
                ]);

                Log::info('Payment record created', [
                    'order_id' => $order->orderID,
                    'payment_id' => $paymentID,
                    'amount' => $request->total_amount
                ]);
            }

            // Clear user's cart after successful order
            $cartDeleted = Cart::where('userID', $user->userID)->delete();
            
            Log::info('Cart cleared after order', [
                'user_id' => $user->userID,
                'cart_items_deleted' => $cartDeleted
            ]);

            DB::commit();

            // Generate order reference for display
            $orderReference = 'ORD-' . date('YmdHis') . '-' . str_pad($order->orderID, 6, '0', STR_PAD_LEFT);

            // Send email notification based on payment status
            try {
                $this->sendOrderEmailNotification($order, $user, $paymentStatus, $orderReference);
            } catch (\Exception $emailError) {
                Log::error('Failed to send order email notification: ' . $emailError->getMessage(), [
                    'order_id' => $order->orderID,
                    'user_id' => $user->userID
                ]);
                // Don't fail the order if email fails
            }

            Log::info('Order process completed successfully', [
                'order_id' => $order->orderID,
                'order_reference' => $orderReference,
                'user_id' => $user->userID,
                'patient_id' => $patient->patientID,
                'total_amount' => $request->total_amount,
                'items_count' => count($request->items),
                'payment_method' => $paymentMethod,
                'payment_status' => $paymentStatus,
                'order_status' => $orderStatus
            ]);

            // Fetch complete order details with relationships
            $completeOrder = Order::with(['orderItems.medicalSupply', 'payment'])
                ->where('orderID', $order->orderID)
                ->first();

            return response()->json([
                'success' => true,
                'message' => 'Order created successfully',
                'order' => $completeOrder,
                'order_id' => $order->orderID,
                'order_reference' => $orderReference
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            
            Log::error('Error creating order: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
                'user_id' => Auth::id(),
                'request' => $request->all()
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to create order: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Send email notification based on order status
     */
    private function sendOrderEmailNotification($order, $user, $paymentStatus, $orderReference)
    {
        try {
            $orderItems = OrderItem::with('medicalSupply')
                ->where('orderID', $order->orderID)
                ->get();

            $orderData = [
                'order_reference' => $orderReference,
                'order_id' => $order->orderID,
                'patient_name' => $user->first_name . ' ' . $user->last_name,
                'order_date' => $order->order_date,
                'scheduled_pickup_date' => $order->scheduled_pickup_date,
                'total_amount' => $order->total_amount,
                'subtotal' => $order->subtotal,
                'discount_amount' => $order->discount_amount,
                'discount_percentage' => $order->discount_percentage,
                'payment_method' => $order->payment_method,
                'items' => $orderItems->map(function($item) {
                    return [
                        'name' => $item->medicalSupply->name,
                        'quantity' => $item->quantity,
                        'unit_price' => $item->unit_price,
                        'total_price' => $item->total_price
                    ];
                })
            ];

            if ($paymentStatus === 'reserved') {
                Mail::to($user->email)->send(new OrderReserved($orderData));
                Log::info('Order reservation email sent', [
                    'order_id' => $order->orderID,
                    'user_email' => $user->email
                ]);
            } elseif ($paymentStatus === 'paid') {
                Mail::to($user->email)->send(new PaymentConfirmation($orderData));
                Log::info('Payment confirmation email sent', [
                    'order_id' => $order->orderID,
                    'user_email' => $user->email
                ]);
            } else {
                Mail::to($user->email)->send(new OrderConfirmation($orderData));
                Log::info('Order confirmation email sent', [
                    'order_id' => $order->orderID,
                    'user_email' => $user->email
                ]);
            }

        } catch (\Exception $e) {
            Log::error('Email sending failed: ' . $e->getMessage(), [
                'order_id' => $order->orderID,
                'user_email' => $user->email
            ]);
            throw $e;
        }
    }

    /**
     * Create payment intent for order (client-side approach)
     */
    public function createPaymentIntent(Request $request, $orderID)
    {
        DB::beginTransaction();
        
        try {
            $user = Auth::user();
            
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'User not authenticated'
                ], 401);
            }

            $order = Order::where('orderID', $orderID)
                ->where('userID', $user->userID)
                ->first();

            if (!$order) {
                return response()->json([
                    'success' => false,
                    'message' => 'Order not found'
                ], 404);
            }

            // Check if order can be paid - allow both 'reserved' and 'pending' statuses
            if (!in_array($order->payment_status, ['reserved', 'pending'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Order is not available for payment. Current status: ' . $order->payment_status
                ], 400);
            }

            $amountInCents = (int)($order->total_amount * 100);
            
            Log::info('Creating PayMongo payment intent for client-side', [
                'order_id' => $orderID,
                'amount' => $amountInCents
            ]);

            // Create Payment Intent only - client will handle payment method creation
            $paymentIntent = $this->createPaymentIntentManual([
                'amount' => $amountInCents,
                'currency' => 'PHP',
                'payment_method_allowed' => ['card'],
                'capture_type' => 'automatic',
                'description' => 'Payment for Order #' . $order->orderID,
                'statement_descriptor' => 'CAPD MEDICAL DEPT',
                'metadata' => [
                    'order_id' => (string)$order->orderID,
                    'user_id' => (string)$user->userID
                ]
            ]);

            // Update order status to indicate payment is being processed
            $order->update([
                'payment_status' => 'pending',
                'order_status' => 'confirmed'
            ]);

            DB::commit();

            Log::info('Payment intent created for client-side', [
                'order_id' => $orderID,
                'payment_intent_id' => $paymentIntent['id'],
                'client_key' => $paymentIntent['attributes']['client_key']
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Payment intent created successfully',
                'payment_intent_id' => $paymentIntent['id'],
                'client_key' => $paymentIntent['attributes']['client_key'],
                'amount' => $amountInCents,
                'public_key' => $this->paymongoPublicKey
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            
            Log::error('Error creating payment intent: ' . $e->getMessage(), [
                'user_id' => Auth::id(),
                'order_id' => $orderID,
                'error_trace' => $e->getTraceAsString()
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to create payment intent: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Process payment for an order with payment method
     */
    public function processPaymentWithMethod(Request $request, $orderID)
    {
        DB::beginTransaction();
        
        try {
            $user = Auth::user();
            
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'User not authenticated'
                ], 401);
            }

            $order = Order::where('orderID', $orderID)
                ->where('userID', $user->userID)
                ->first();

            if (!$order) {
                return response()->json([
                    'success' => false,
                    'message' => 'Order not found'
                ], 404);
            }

            $validator = Validator::make($request->all(), [
                'payment_method_id' => 'required|string',
                'payment_intent_id' => 'required|string'
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }

            // Attach payment method to payment intent
            $attachedIntent = $this->attachPaymentMethodToIntent(
                $request->payment_intent_id,
                $request->payment_method_id
            );

            Log::info('Payment method attached to intent', [
                'order_id' => $orderID,
                'payment_intent_id' => $request->payment_intent_id,
                'payment_method_id' => $request->payment_method_id,
                'status' => $attachedIntent['attributes']['status']
            ]);

            if ($attachedIntent['attributes']['status'] === 'succeeded') {
                // Update order status
                $order->update([
                    'payment_status' => 'paid',
                    'order_status' => 'ready_for_pickup',
                    'payment_reference' => $attachedIntent['id']
                ]);

                // Create payment record
                $paymentID = 'PAY-' . date('YmdHis') . strtoupper(substr(uniqid(), -6));
                
                Payment::create([
                    'paymentID' => $paymentID,
                    'orderID' => $order->orderID,
                    'amount' => $order->total_amount,
                    'payment_method' => 'card',
                    'payment_reference' => $attachedIntent['id'],
                    'status' => 'completed',
                    'payment_date' => now()
                ]);

                // Send payment confirmation email
                try {
                    $orderReference = 'ORD-' . date('YmdHis') . '-' . str_pad($order->orderID, 6, '0', STR_PAD_LEFT);
                    $this->sendPaymentConfirmationEmail($order, $user, $orderReference);
                } catch (\Exception $emailError) {
                    Log::error('Failed to send payment confirmation email: ' . $emailError->getMessage());
                    // Continue even if email fails
                }

                DB::commit();

                Log::info('Payment completed successfully', [
                    'order_id' => $orderID,
                    'payment_intent_id' => $request->payment_intent_id,
                    'payment_id' => $paymentID
                ]);

                // Fetch updated order details
                $updatedOrder = Order::with(['orderItems.medicalSupply', 'payment'])
                    ->where('orderID', $order->orderID)
                    ->first();

                return response()->json([
                    'success' => true,
                    'message' => 'Payment completed successfully',
                    'payment_status' => 'paid',
                    'order_status' => 'ready_for_pickup',
                    'order' => $updatedOrder
                ]);
            } else {
                DB::rollBack();
                
                Log::warning('Payment not completed', [
                    'order_id' => $orderID,
                    'payment_intent_id' => $request->payment_intent_id,
                    'payment_status' => $attachedIntent['attributes']['status']
                ]);
                
                return response()->json([
                    'success' => false,
                    'message' => 'Payment not completed. Status: ' . $attachedIntent['attributes']['status'],
                    'payment_status' => $attachedIntent['attributes']['status']
                ], 400);
            }

        } catch (\Exception $e) {
            DB::rollBack();
            
            Log::error('Error processing payment with method: ' . $e->getMessage(), [
                'user_id' => Auth::id(),
                'order_id' => $orderID,
                'error_trace' => $e->getTraceAsString()
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to process payment: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Send payment confirmation email
     */
    private function sendPaymentConfirmationEmail($order, $user, $orderReference)
    {
        try {
            $orderItems = OrderItem::with('medicalSupply')
                ->where('orderID', $order->orderID)
                ->get();

            $orderData = [
                'order_reference' => $orderReference,
                'order_id' => $order->orderID,
                'patient_name' => $user->first_name . ' ' . $user->last_name,
                'order_date' => $order->order_date,
                'scheduled_pickup_date' => $order->scheduled_pickup_date,
                'total_amount' => $order->total_amount,
                'subtotal' => $order->subtotal,
                'discount_amount' => $order->discount_amount,
                'discount_percentage' => $order->discount_percentage,
                'payment_method' => $order->payment_method,
                'payment_reference' => $order->payment_reference,
                'items' => $orderItems->map(function($item) {
                    return [
                        'name' => $item->medicalSupply->name,
                        'quantity' => $item->quantity,
                        'unit_price' => $item->unit_price,
                        'total_price' => $item->total_price
                    ];
                })
            ];

            Mail::to($user->email)->send(new PaymentConfirmation($orderData));
            
            Log::info('Payment confirmation email sent successfully', [
                'order_id' => $order->orderID,
                'user_email' => $user->email
            ]);

        } catch (\Exception $e) {
            Log::error('Payment confirmation email failed: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Verify payment status using manual API call
     */
    public function verifyPayment(Request $request, $orderID)
    {
        DB::beginTransaction();
        
        try {
            $user = Auth::user();
            
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'User not authenticated'
                ], 401);
            }

            $order = Order::where('orderID', $orderID)
                ->where('userID', $user->userID)
                ->first();

            if (!$order) {
                return response()->json([
                    'success' => false,
                    'message' => 'Order not found'
                ], 404);
            }

            $validator = Validator::make($request->all(), [
                'payment_intent_id' => 'required|string'
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }

            // Retrieve payment intent from PayMongo manually
            $paymentIntent = $this->retrievePaymentIntentManual($request->payment_intent_id);

            Log::info('Payment verification', [
                'order_id' => $orderID,
                'payment_intent_id' => $request->payment_intent_id,
                'payment_status' => $paymentIntent['attributes']['status']
            ]);

            if ($paymentIntent['attributes']['status'] === 'succeeded') {
                // Update order status
                $order->update([
                    'payment_status' => 'paid',
                    'order_status' => 'ready_for_pickup',
                    'payment_reference' => $paymentIntent['id']
                ]);

                // Create payment record
                $paymentID = 'PAY-' . date('YmdHis') . strtoupper(substr(uniqid(), -6));
                
                Payment::create([
                    'paymentID' => $paymentID,
                    'orderID' => $order->orderID,
                    'amount' => $order->total_amount,
                    'payment_method' => 'card',
                    'payment_reference' => $paymentIntent['id'],
                    'status' => 'completed',
                    'payment_date' => now()
                ]);

                // Send payment confirmation email
                try {
                    $orderReference = 'ORD-' . date('YmdHis') . '-' . str_pad($order->orderID, 6, '0', STR_PAD_LEFT);
                    $this->sendPaymentConfirmationEmail($order, $user, $orderReference);
                } catch (\Exception $emailError) {
                    Log::error('Failed to send payment confirmation email during verification: ' . $emailError->getMessage());
                }

                DB::commit();

                Log::info('Payment verified and order updated', [
                    'order_id' => $orderID,
                    'payment_intent_id' => $request->payment_intent_id,
                    'payment_id' => $paymentID,
                    'status' => 'paid'
                ]);

                // Fetch updated order details
                $updatedOrder = Order::with(['orderItems.medicalSupply', 'payment'])
                    ->where('orderID', $order->orderID)
                    ->first();

                return response()->json([
                    'success' => true,
                    'message' => 'Payment verified successfully',
                    'payment_status' => 'paid',
                    'order_status' => 'ready_for_pickup',
                    'order' => $updatedOrder
                ]);
            } else {
                DB::rollBack();
                
                Log::warning('Payment not completed', [
                    'order_id' => $orderID,
                    'payment_intent_id' => $request->payment_intent_id,
                    'payment_status' => $paymentIntent['attributes']['status']
                ]);
                
                return response()->json([
                    'success' => false,
                    'message' => 'Payment not completed. Status: ' . $paymentIntent['attributes']['status'],
                    'payment_status' => $paymentIntent['attributes']['status']
                ], 400);
            }

        } catch (\Exception $e) {
            DB::rollBack();
            
            Log::error('Error verifying payment: ' . $e->getMessage(), [
                'user_id' => Auth::id(),
                'order_id' => $orderID,
                'error_trace' => $e->getTraceAsString()
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to verify payment: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Manual PayMongo API call to create payment intent
     */
    private function createPaymentIntentManual($data)
    {
        $url = 'https://api.paymongo.com/v1/payment_intents';
        
        $payload = [
            'data' => [
                'attributes' => $data
            ]
        ];

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Authorization: Basic ' . base64_encode($this->paymongoSecretKey . ':')
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($curlError) {
            throw new \Exception('cURL Error: ' . $curlError);
        }

        if ($httpCode !== 200) {
            throw new \Exception('PayMongo API error (HTTP ' . $httpCode . '): ' . $response);
        }

        $result = json_decode($response, true);
        
        if (!isset($result['data'])) {
            throw new \Exception('Invalid PayMongo response: ' . $response);
        }

        return $result['data'];
    }

    /**
     * Manual PayMongo API call to retrieve payment intent
     */
    private function retrievePaymentIntentManual($paymentIntentId)
    {
        $url = 'https://api.paymongo.com/v1/payment_intents/' . $paymentIntentId;

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Authorization: Basic ' . base64_encode($this->paymongoSecretKey . ':')
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($curlError) {
            throw new \Exception('cURL Error: ' . $curlError);
        }

        if ($httpCode !== 200) {
            throw new \Exception('PayMongo API error (HTTP ' . $httpCode . '): ' . $response);
        }

        $result = json_decode($response, true);
        
        if (!isset($result['data'])) {
            throw new \Exception('Invalid PayMongo response: ' . $response);
        }

        return $result['data'];
    }

    /**
     * Attach payment method to payment intent
     */
    private function attachPaymentMethodToIntent($paymentIntentId, $paymentMethodId)
    {
        $url = 'https://api.paymongo.com/v1/payment_intents/' . $paymentIntentId . '/attach';
        
        $payload = [
            'data' => [
                'attributes' => [
                    'payment_method' => $paymentMethodId,
                    'return_url' => url('/payment-success')
                ]
            ]
        ];

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Authorization: Basic ' . base64_encode($this->paymongoSecretKey . ':')
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($curlError) {
            throw new \Exception('cURL Error: ' . $curlError);
        }

        if ($httpCode !== 200) {
            throw new \Exception('PayMongo API error (HTTP ' . $httpCode . '): ' . $response);
        }

        $result = json_decode($response, true);
        
        if (!isset($result['data'])) {
            throw new \Exception('Invalid PayMongo response: ' . $response);
        }

        return $result['data'];
    }

    /**
     * Get user's order history
     */
    public function getUserOrders(Request $request)
    {
        try {
            $user = Auth::user();
            
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'User not authenticated'
                ], 401);
            }

            $orders = Order::with(['orderItems.medicalSupply', 'payment'])
                ->where('userID', $user->userID)
                ->orderBy('created_at', 'desc')
                ->get()
                ->map(function($order) {
                    // Generate display reference
                    $orderReference = 'ORD-' . $order->created_at->format('YmdHis') . '-' . str_pad($order->orderID, 6, '0', STR_PAD_LEFT);
                    
                    return [
                        'id' => $order->orderID,
                        'order_reference' => $orderReference,
                        'total_amount' => (float) $order->total_amount,
                        'subtotal' => (float) $order->subtotal,
                        'discount_percentage' => (float) $order->discount_percentage,
                        'discount_amount' => (float) $order->discount_amount,
                        'payment_method' => $order->payment_method,
                        'payment_status' => $order->payment_status,
                        'order_status' => $order->order_status,
                        'payment_reference' => $order->payment_reference,
                        'order_date' => $order->order_date?->toISOString(),
                        'scheduled_pickup_date' => $order->scheduled_pickup_date,
                        'created_at' => $order->created_at?->toISOString(),
                        'items' => $order->orderItems->map(function($item) {
                            return [
                                'name' => $item->medicalSupply->name ?? 'Unknown Product',
                                'quantity' => $item->quantity,
                                'unit_price' => (float) $item->unit_price,
                                'total_price' => (float) $item->total_price,
                                'image' => $item->medicalSupply->image ?? null,
                                'imageUrl' => $item->medicalSupply->image ? 
                                    asset('assets/images/Medical supplies/' . $item->medicalSupply->image) : null
                            ];
                        }),
                        'payment' => $order->payment ? [
                            'paymentID' => $order->payment->paymentID,
                            'amount' => (float) $order->payment->amount,
                            'status' => $order->payment->status,
                            'payment_date' => $order->payment->payment_date?->toISOString()
                        ] : null
                    ];
                });

            return response()->json([
                'success' => true,
                'orders' => $orders,
                'total_orders' => $orders->count()
            ]);

        } catch (\Exception $e) {
            Log::error('Error fetching user orders: ' . $e->getMessage(), [
                'user_id' => Auth::id()
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch orders: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get specific order details
     */
    public function getOrderDetails($orderID)
    {
        try {
            $user = Auth::user();
            
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'User not authenticated'
                ], 401);
            }

            $order = Order::with(['orderItems.medicalSupply', 'payment', 'patient'])
                ->where('orderID', $orderID)
                ->where('userID', $user->userID)
                ->first();

            if (!$order) {
                return response()->json([
                    'success' => false,
                    'message' => 'Order not found'
                ], 404);
            }

            // Generate display reference
            $orderReference = 'ORD-' . $order->created_at->format('YmdHis') . '-' . str_pad($order->orderID, 6, '0', STR_PAD_LEFT);

            $orderDetails = [
                'id' => $order->orderID,
                'order_reference' => $orderReference,
                'total_amount' => (float) $order->total_amount,
                'subtotal' => (float) $order->subtotal,
                'discount_percentage' => (float) $order->discount_percentage,
                'discount_amount' => (float) $order->discount_amount,
                'payment_method' => $order->payment_method,
                'payment_status' => $order->payment_status,
                'order_status' => $order->order_status,
                'payment_reference' => $order->payment_reference,
                'order_date' => $order->order_date?->toISOString(),
                'scheduled_pickup_date' => $order->scheduled_pickup_date,
                'created_at' => $order->created_at?->toISOString(),
                'patient' => $order->patient ? [
                    'patientID' => $order->patient->patientID,
                    'hospitalNumber' => $order->patient->hospitalNumber
                ] : null,
                'items' => $order->orderItems->map(function($item) {
                    return [
                        'name' => $item->medicalSupply->name ?? 'Unknown Product',
                        'category' => $item->medicalSupply->category ?? 'General',
                        'quantity' => $item->quantity,
                        'unit_price' => (float) $item->unit_price,
                        'total_price' => (float) $item->total_price,
                        'image' => $item->medicalSupply->image ?? null,
                        'imageUrl' => $item->medicalSupply->image ? 
                            asset('assets/images/Medical supplies/' . $item->medicalSupply->image) : null
                    ];
                }),
                'payment' => $order->payment ? [
                    'paymentID' => $order->payment->paymentID,
                    'amount' => (float) $order->payment->amount,
                    'payment_method' => $order->payment->payment_method,
                    'status' => $order->payment->status,
                    'payment_reference' => $order->payment->payment_reference,
                    'payment_date' => $order->payment->payment_date?->toISOString()
                ] : null
            ];

            return response()->json([
                'success' => true,
                'order' => $orderDetails
            ]);

        } catch (\Exception $e) {
            Log::error('Error fetching order details: ' . $e->getMessage(), [
                'user_id' => Auth::id(),
                'order_id' => $orderID
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch order details: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Cancel order
     */
    public function cancelOrder($orderID)
    {
        DB::beginTransaction();
        
        try {
            $user = Auth::user();
            
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'User not authenticated'
                ], 401);
            }

            $order = Order::where('orderID', $orderID)
                ->where('userID', $user->userID)
                ->first();

            if (!$order) {
                return response()->json([
                    'success' => false,
                    'message' => 'Order not found'
                ], 404);
            }

            // Check if order can be cancelled
            if (!in_array($order->order_status, ['confirmed', 'pending', 'reserved'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Order cannot be cancelled at this stage'
                ], 400);
            }

            // Restore stock
            $orderItems = OrderItem::where('orderID', $order->orderID)->get();
            foreach ($orderItems as $item) {
                $medicalSupply = MedicalSupply::where('supplyID', $item->supplyID)->first();
                if ($medicalSupply) {
                    $medicalSupply->increment('stock', $item->quantity);
                }
            }

            // Update order status
            $order->update([
                'order_status' => 'cancelled',
                'payment_status' => 'cancelled'
            ]);

            DB::commit();

            Log::info('Order cancelled successfully', [
                'order_id' => $orderID,
                'user_id' => $user->userID
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Order cancelled successfully'
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            
            Log::error('Error cancelling order: ' . $e->getMessage(), [
                'user_id' => Auth::id(),
                'order_id' => $orderID
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to cancel order: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get orders that are ready for payment (reserved orders)
     */
    public function getPayableOrders(Request $request)
    {
        try {
            $user = Auth::user();
            
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'User not authenticated'
                ], 401);
            }

            $orders = Order::with(['orderItems.medicalSupply'])
                ->where('userID', $user->userID)
                ->where('payment_status', 'reserved')
                ->where('order_status', 'reserved')
                ->orderBy('created_at', 'desc')
                ->get()
                ->map(function($order) {
                    $orderReference = 'ORD-' . $order->created_at->format('YmdHis') . '-' . str_pad($order->orderID, 6, '0', STR_PAD_LEFT);
                    
                    return [
                        'id' => $order->orderID,
                        'order_reference' => $orderReference,
                        'total_amount' => (float) $order->total_amount,
                        'payment_method' => $order->payment_method,
                        'scheduled_pickup_date' => $order->scheduled_pickup_date,
                        'created_at' => $order->created_at?->toISOString(),
                        'items' => $order->orderItems->map(function($item) {
                            return [
                                'name' => $item->medicalSupply->name ?? 'Unknown Product',
                                'quantity' => $item->quantity,
                                'unit_price' => (float) $item->unit_price
                            ];
                        })
                    ];
                });

            return response()->json([
                'success' => true,
                'orders' => $orders,
                'total_orders' => $orders->count()
            ]);

        } catch (\Exception $e) {
            Log::error('Error fetching payable orders: ' . $e->getMessage(), [
                'user_id' => Auth::id()
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch payable orders: $e->getMessage()'
            ], 500);
        }
    }

    /**
     * Create payment method via backend
     */
    public function createPaymentMethod(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'type' => 'required|in:card',
                'card.number' => 'required|string|size:16',
                'card.exp_month' => 'required|integer|between:1,12',
                'card.exp_year' => 'required|integer|min:' . date('y'),
                'card.cvc' => 'required|string|size:3',
                'billing.name' => 'required|string',
                'billing.email' => 'required|email',
                'billing.phone' => 'required|string'
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }

            // IMPORTANT: Ensure you're using TEST secret key

            $payload = [
                'data' => [
                    'attributes' => [
                        'type' => $request->type,
                        'details' => [
                            'card_number' => $request->input('card.number'),
                            'exp_month' => (int)$request->input('card.exp_month'),
                            'exp_year' => (int)$request->input('card.exp_year'),
                            'cvc' => $request->input('card.cvc')
                        ],
                        'billing' => [
                            'name' => $request->input('billing.name'),
                            'email' => $request->input('billing.email'),
                            'phone' => $request->input('billing.phone')
                        ]
                    ]
                ]
            ];

            $url = 'https://api.paymongo.com/v1/payment_methods';
            
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'Content-Type: application/json',
                'Authorization: Basic ' . base64_encode($paymongoSecretKey . ':')
            ]);

            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);

            if ($curlError) {
                throw new \Exception('cURL Error: ' . $curlError);
            }

            if ($httpCode !== 200) {
                $errorResponse = json_decode($response, true);
                $errorMessage = 'PayMongo API error (HTTP ' . $httpCode . ')';
                if (isset($errorResponse['errors'])) {
                    $errorDetails = array_map(function($error) {
                        return $error['detail'] ?? 'Unknown error';
                    }, $errorResponse['errors']);
                    $errorMessage .= ': ' . implode(', ', $errorDetails);
                }
                throw new \Exception($errorMessage);
            }

            $result = json_decode($response, true);
            
            if (!isset($result['data'])) {
                throw new \Exception('Invalid PayMongo response');
            }

            return response()->json([
                'success' => true,
                'payment_method_id' => $result['data']['id']
            ]);

        } catch (\Exception $e) {
            Log::error('Error creating payment method: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to create payment method: ' . $e->getMessage()
            ], 500);
        }
    }
}