<?php

namespace App\Http\Controllers;

use App\Mail\ContactMail;
use App\Mail\OrderConfirmationMail;
use App\Models\BlockedCustomer;
use App\Models\BlockedCustomerOrder;
use App\Models\Category;
use App\Models\CompanyDetails;
use App\Models\Contact;
use App\Models\ContactEmail;
use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\Credential;
use App\Models\GiftCard;
use App\Models\GiftcardPackage;
use App\Models\Master;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemOption;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductOptionItem;
use App\Models\ProductVariant;
use App\Models\Section;
use App\Models\Slider;
use App\Models\User;
use App\Models\UserPoint;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use OpenGraph;
use SEOMeta;
use Stripe\Checkout\Session;
use Stripe\Stripe;
use Twitter;

class FrontendController extends Controller
{
    /**
     * Website ordering hours. Must stay in sync with the
     * SHOP_HOURS object in cart.js / header.blade.php.
     * Times are in Europe/London (see config/app.php timezone).
     */
    private const SHOP_HOURS = [
        'Monday'    => ['open' => '16:30', 'close' => '23:30'],
        'Tuesday'   => ['open' => '16:30', 'close' => '23:30'],
        'Wednesday' => ['open' => '16:30', 'close' => '23:30'],
        'Thursday'  => ['open' => '16:30', 'close' => '23:30'],
        'Friday'    => ['open' => '16:30', 'close' => '23:30'],
        'Saturday'  => ['open' => '16:30', 'close' => '23:30'],
        'Sunday'    => ['open' => '16:30', 'close' => '22:00'],
    ];

    /**
     * Check whether website ordering is currently open.
     * Uses Europe/London explicitly so a server in UTC (or
     * anywhere else) still enforces UK shop time incl. DST.
     *
     * @return array{open: bool, message: string, day: string, now: string}
     */
    private function checkShopOpen(?Carbon $now = null): array
    {
        $now = $now ? $now->copy()->tz('Europe/London') : Carbon::now('Europe/London');
        $day = $now->format('l');

        $hours = self::SHOP_HOURS[$day] ?? null;
        if (!$hours) {
            return [
                'open' => false,
                'message' => 'We are closed right now.',
                'day' => $day,
                'now' => $now->format('Y-m-d H:i'),
            ];
        }

        [$openH, $openM] = array_map('intval', explode(':', $hours['open']));
        [$closeH, $closeM] = array_map('intval', explode(':', $hours['close']));

        $openAt = $now->copy()->setTime($openH, $openM, 0);
        $closeAt = $now->copy()->setTime($closeH, $closeM, 0);

        if ($now->lt($openAt) || $now->gte($closeAt)) {
            $openLabel = $openAt->format('g:i A');
            $closeLabel = $closeAt->format('g:i A');

            return [
                'open' => false,
                'message' => "Sorry, we are closed now and not taking online orders. Our {$day} opening hours are {$openLabel} – {$closeLabel}. Please place your order during opening hours.",
                'day' => $day,
                'now' => $now->format('Y-m-d H:i'),
            ];
        }

        return [
            'open' => true,
            'message' => 'Open',
            'day' => $day,
            'now' => $now->format('Y-m-d H:i'),
        ];
    }

    public function index()
    {
      $company = CompanyDetails::first();
      $hero = Master::firstOrCreate(['name' => 'hero']);
      $findUs = Master::firstOrCreate(['name' => 'find-us']);
      $sliders = Slider::where('status', 1)->latest()->get();

      $sections = Section::where('status', 1)
          ->orderBy('sl', 'asc')
          ->get();

      $this->seo(
          $company?->meta_title ?? '',
          $company?->meta_description ?? '',
          $company?->meta_keywords ?? '',
          $company?->meta_image ? asset('uploads/company/meta/' . $company->meta_image) : null
      );

      return view('frontend.index', compact('hero', 'findUs', 'sliders','sections','company'));
    }

    public function productDetails($slug)
    {
        $product = Product::with('category', 'tag', 'activeVariants', 'activeOptions.activeItems.product')
            ->where('slug', $slug)
            ->where('status', 1)
            ->firstOrFail();

        $this->seo(
            $product->title . ' - ' . config('app.name'),
            $product->short_description ?? $product->long_description,
            $product->title . ', ' . $product->category->name,
            asset($product->image)
        );

        return view('frontend.product-details', compact('product'));
    }

    public function checkDelivery(Request $request)
    {
        $request->validate([
            'postcode' => 'required|string',
            'latitude' => 'required|numeric',
            'longitude' => 'required|numeric',
        ]);

        $centerLatitude = 53.223912;
        $centerLongitude = -0.532985;
        $deliveryRadius = 4;

        $user = auth()->user();

        $lat1Rad = deg2rad($centerLatitude);
        $lon1Rad = deg2rad($centerLongitude);
        $lat2Rad = deg2rad((float) $request->latitude);
        $lon2Rad = deg2rad((float) $request->longitude);

        $dlat = $lat2Rad - $lat1Rad;
        $dlon = $lon2Rad - $lon1Rad;

        $a = sin($dlat / 2) ** 2 +
            cos($lat1Rad) * cos($lat2Rad) *
            sin($dlon / 2) ** 2;

        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
        $distance = 3959 * $c;

        if ($distance <= $deliveryRadius) {
            if ($user && $user->hasActiveDeliverySubscription()) {
                $deliveryCharge = 0.00;
            } else {
                $deliveryCharge = 2.00;
            }

            return response()->json([
                'available' => true,
                'delivery_charge' => $deliveryCharge,
                'distance' => round($distance, 2),
                'message' => 'Delivery available'
            ]);
        }

        return response()->json([
            'available' => false,
            'distance' => round($distance, 2),
            'message' => 'Outside delivery area'
        ], 422);
    }

    public function getAddresses(Request $request)
    {
        $request->validate([
            'postcode' => 'required|string',
            'latitude' => 'required|numeric',
            'longitude' => 'required|numeric',
        ]);

        $postcode = strtoupper(trim($request->postcode));

        $centerLatitude  = 53.223912;
        $centerLongitude = -0.532985;

        $user = auth()->user();

        $latitude  = (float) $request->latitude;
        $longitude = (float) $request->longitude;

        $lat1Rad = deg2rad($centerLatitude);
        $lon1Rad = deg2rad($centerLongitude);
        $lat2Rad = deg2rad($latitude);
        $lon2Rad = deg2rad($longitude);

        $dlat = $lat2Rad - $lat1Rad;
        $dlon = $lon2Rad - $lon1Rad;

        $a = sin($dlat / 2) * sin($dlat / 2) +
            cos($lat1Rad) * cos($lat2Rad) *
            sin($dlon / 2) * sin($dlon / 2);

        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
        $distance = 3959 * $c;

        if ($distance > 1000) {
            return response()->json([
                'message'  => 'Outside service area — too far for collection',
                'distance' => round($distance, 2),
            ], 422);
        }

        $addresses = $this->getAddressesFromNominatim($latitude, $longitude, $postcode);

        if (empty($addresses)) {
            return response()->json([
                'message' => 'No addresses found for this area',
            ], 422);
        }

        if ($distance > 4) {
            return response()->json([
                'available'       => false,
                'collection_only' => true,
                'delivery_charge' => 0.00,
                'distance'        => round($distance, 2),
                'postcode'        => $postcode,
                'addresses'       => $addresses,
                'message'         => 'Collection only area',
            ]);
        }

        if ($user && $user->hasActiveDeliverySubscription()) {
            $deliveryCharge = 0.00;
        } else {
            $deliveryCharge = 2.00;
        }

        return response()->json([
            'available'       => true,
            'collection_only' => false,
            'delivery_charge' => (float) $deliveryCharge,
            'distance'        => round($distance, 2),
            'postcode'        => $postcode,
            'addresses'       => $addresses,
            'message'         => 'Delivery available',
        ]);
    }

    private function getAddressesFromNominatim($latitude, $longitude, $postcode)
    {
        try {
            $url = "https://nominatim.openstreetmap.org/reverse?format=json&lat=" . $latitude . "&lon=" . $longitude . "&zoom=18&addressdetails=1";
            
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 5);
            curl_setopt($ch, CURLOPT_USERAGENT, 'Restaurant App');
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            
            $response = curl_exec($ch);
            curl_close($ch);

            if (!$response) {
                return [];
            }

            $data = json_decode($response, true);

            if (!$data || !isset($data['address'])) {
                return [];
            }

            $address = $data['address'];
            $city = $address['city'] ?? $address['town'] ?? $address['village'] ?? '';
            $street = $address['road'] ?? '';
            $houseNumber = $address['house_number'] ?? '1';

            if (!$street || !$city) {
                return [];
            }

            $addresses = [];
            $baseNumber = (int) $houseNumber;

            for ($i = 0; $i < 5; $i++) {
                $addresses[] = [
                    'id' => $i,
                    'street' => ($baseNumber + ($i * 2)) . ' ' . $street,
                    'city' => $city,
                    'postcode' => $postcode,
                    'display' => ($baseNumber + ($i * 2)) . ' ' . $street . ', ' . $city
                ];
            }

            return $addresses;

        } catch (\Exception $e) {
            return [];
        }
    }

    public function product(Request $request)
    {
        $product = Product::with('category', 'tag', 'activeVariants', 'activeOptions.activeItems.product')->find($request->id);

        if (!$product) {
            return response()->json(['error' => 'Product not found'], 404);
        }

        $html = view('frontend.product', compact('product'))->render();

        return response()->json(['html' => $html]);
    }

    public function getCategoryProducts(Request $request)
    {
        $categoryName = $request->query('category_name');

        if (empty($categoryName)) {
            return response()->json([
                'success' => false,
                'message' => 'Category name is required'
            ], 400);
        }

        $category = Category::whereRaw('LOWER(name) = ?', [strtolower(trim($categoryName))])
                            ->first();

        if (!$category) {
            return response()->json([
                'success' => false,
                'message' => 'Category not found'
            ], 404);
        }

        $products = Product::where('category_id', $category->id)
            ->where('status', 1)
            ->where('stock_status', 'in_stock')
            ->select('id', 'title', 'price', 'image', 'sku_ref')
            ->orderBy('title', 'asc')
            ->get();

        return response()->json([
            'success' => true,
            'products' => $products,
            'category_name' => $category->name
        ]);
    }

    public function menu()
    {
        $menu = Master::firstOrCreate(['name' => 'Menu']);
        $this->seo(
            $menu->meta_title ?: 'Menu | Proper Takeaways',
            $menu->meta_description ?: 'Browse the full Proper Takeaways menu — smash burgers, pizza, wraps, kebabs, bowls, vegan options and more, delivered fresh to your door in Lincoln.',
            $menu->meta_keywords,
            $menu->meta_image ? asset('uploads/meta_image/' . $menu->meta_image) : null
        );

        $products = Product::where('status', 1)
            ->orderBy('sl', 'asc')
            ->get();
       return view('frontend.menu', compact('products'));
    }

    public function ourStory()
    {
        $menu = Master::firstOrCreate(['name' => 'our-story']);
        $this->seo(
            $menu->meta_title ?: 'Our Story | Proper Takeaways',
            $menu->meta_description ?: 'Discover the story behind Proper Takeaways in Lincoln — one order, one delivery, and a menu that brings the whole family together.',
            $menu->meta_keywords,
            $menu->meta_image ? asset('uploads/meta_image/' . $menu->meta_image) : null
        );
        return view('frontend.our-story');
    }

    public function giftCards()
    {
        $menu = Master::firstOrCreate(['name' => 'gift-cards']);
        $this->seo(
            $menu->meta_title ?: 'Gift Cards | Proper Takeaways',
            $menu->meta_description ?: 'Buy a Proper Takeaways gift card — the perfect gift for burger, pizza and wrap lovers, redeemable on delicious freshly prepared food.',
            $menu->meta_keywords,
            $menu->meta_image ? asset('uploads/meta_image/' . $menu->meta_image) : null
        );
        $packages = GiftcardPackage::where('is_active', true)->orderBy('amount', 'asc')->get();
        $logo = CompanyDetails::select('company_logo')->first()->company_logo;
        return view('frontend.gift-cards', compact('packages', 'logo'));
    }

    public function giftCardCheckout(Request $request)
    {
        $request->validate([
            'package_id' => 'required|exists:giftcard_packages,id',
            'payment_method' => 'required|in:stripe,paypal'
        ]);

        return DB::transaction(function () use ($request) {
            $package = GiftcardPackage::where('id', $request->package_id)
                                    ->where('is_active', true)
                                    ->firstOrFail();
            
            $user = auth()->user();

            $payment = Payment::create([
                'user_id'        => $user->id ?? null,
                'payment_type'   => 'giftcard',
                'reference_id'   => $package->id,
                'amount'         => $package->amount,
                'currency'       => 'GBP',
                'payment_method' => $request->payment_method,
                'status'         => 'pending',
                'metadata'       => [
                    'package_id'   => $package->id,
                    'package_name' => $package->name,
                    'ip_address'   => $request->ip()
                ],
            ]);

            session([
                'active_payment_id' => $payment->id,
                'giftcard_checkout' => [
                    'package_id'     => $package->id,
                    'user_id'        => $user->id,
                    'payment_method' => $request->payment_method
                ]
            ]);

            if ($request->payment_method === 'stripe') {
                return $this->initiateStripeGiftCardPayment($package, $user);
            } 
            
            return $this->initiatePayPalGiftCardPayment($package, $user);
        });
    }

    private function initiateStripeGiftCardPayment($package, $user)
    {
        $stripeCredential = Credential::where('gateway', 'Stripe')->first();

        if (!$stripeCredential || !$stripeCredential->client_secret) {
            return response()->json([
                'success' => false,
                'message' => 'Stripe credentials not configured'
            ], 400);
        }

        $paymentId = session('active_payment_id');

        Stripe::setApiKey($stripeCredential->client_secret);

        $session = Session::create([
            'payment_method_types' => ['card'],
            'line_items' => [[
                'price_data' => [
                    'currency' => 'GBP',
                    'product_data' => [
                        'name' => $package->name,
                        'description' => 'Gift Card Purchase',
                        'metadata' => [
                            'payment_record_id' => $paymentId
                        ]
                    ],
                    'unit_amount' => intval($package->amount * 100),
                ],
                'quantity' => 1,
            ]],
            'mode' => 'payment',
            'success_url' => route('giftcard.payment.success') . '?session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => route('giftcard.payment.cancel'),
            'customer_email' => $user->email,
            'metadata' => [
                'payment_id' => $paymentId,
                'type' => 'giftcard'
            ]
        ]);

        Payment::where('id', $paymentId)->update(['transaction_id' => $session->id]);

        return response()->json([
            'success' => true,
            'redirectUrl' => $session->url
        ]);
    }

    private function initiatePayPalGiftCardPayment($package, $user)
    {
        $this->setPayPalConfig();

        $paymentId = session('active_payment_id');

        $provider = new \Srmklive\PayPal\Services\PayPal;
        $provider->setApiCredentials(config('paypal'));
        $provider->getAccessToken();

        $response = $provider->createOrder([
            "intent" => "CAPTURE",
            "application_context" => [
                "return_url" => route('giftcard.payment.success'),
                "cancel_url" => route('giftcard.payment.cancel'),
            ],
            "purchase_units" => [
                [
                    "reference_id" => "PYMT_" . $paymentId,
                    "amount" => [
                        "currency_code" => "GBP",
                        "value" => number_format((float)$package->amount, 2, '.', '')
                    ],
                    "description" => $package->name . ' - Gift Card',
                    "custom_id" => $paymentId
                ]
            ]
        ]);

        if (isset($response['id']) && $response['id'] != null) {
            foreach ($response['links'] as $links) {
                if ($links['rel'] == 'approve') {
                    return response()->json([
                        'success' => true,
                        'redirectUrl' => $links['href']
                    ]);
                }
            }
        }

        return response()->json([
            'success' => false,
            'message' => $response['message'] ?? 'Failed to create PayPal order'
        ], 500);
    }

    public function giftCardPaymentSuccess(Request $request)
    {
        $paymentId = session('active_payment_id');
        $checkoutData = session('giftcard_checkout');

        if (!$paymentId || !$checkoutData) {
            return redirect()->route('gift-cards')->with('error', 'Invalid payment session');
        }

        return DB::transaction(function () use ($request, $paymentId, $checkoutData) {
            $payment = Payment::findOrFail($paymentId);

            if ($payment->status === 'completed' && $payment->reference_id) {
                session()->forget(['giftcard_checkout', 'active_payment_id']);
                return redirect()->route('gift-cards')->with('success', 'Gift card already issued.');
            }

            if ($payment->payment_method === 'paypal') {
                $this->handlePayPalGiftCardPayment($request, $checkoutData);
                $payment->transaction_id = $request->token;
            } else {
                $sessionId = $request->input('session_id');
                if (!$sessionId) {
                    throw new \Exception('Session ID missing');
                }
                $stripeCredential = Credential::where('gateway', 'Stripe')->first();
                Stripe::setApiKey($stripeCredential->client_secret);
                $stripeSession = Session::retrieve($sessionId);
                if ($stripeSession->payment_status !== 'paid') {
                    throw new \Exception('Stripe payment not confirmed');
                }
                $payment->transaction_id = $sessionId;
            }

            $giftCard = GiftCard::create([
                'code'         => $this->generateGiftCardCode(),
                'amount'       => $payment->amount,
                'balance'      => $payment->amount,
                'status'       => 'new',
                'is_active'    => true,
                'purchased_by' => $payment->user_id,
                'purchased_at' => now(),
                'expires_at'   => now()->addYears(10)
            ]);

            $payment->status = 'completed';
            $payment->reference_id = $giftCard->id;
            $payment->save();

            session()->forget(['giftcard_checkout', 'active_payment_id']);

            return redirect()->route('gift-cards')->with('success', 'Gift card purchased successfully! Code: ' . $giftCard->code);
        });
    }

    private function handlePayPalGiftCardPayment(Request $request, $checkoutData)
    {
        $token = $request->input('token');

        if (!$token) {
            throw new \Exception('PayPal token missing');
        }

        $this->setPayPalConfig();

        $provider = new \Srmklive\PayPal\Services\PayPal;
        $provider->setApiCredentials(config('paypal'));
        $provider->getAccessToken();
        $response = $provider->capturePaymentOrder($token);

        if (!isset($response['status']) || $response['status'] !== 'COMPLETED') {
            throw new \Exception($response['message'] ?? 'PayPal payment capture failed');
        }

        return $response; 
    }

    public function giftCardPaymentCancel()
    {
        $paymentId = session('active_payment_id');

        if ($paymentId) {
            Payment::where('id', $paymentId)
                    ->where('status', 'pending')
                    ->update(['status' => 'failed']);
        }

        session()->forget(['giftcard_checkout', 'active_payment_id']);
        
        return redirect()->route('gift-cards')->with('error', 'Payment was cancelled.');
    }

    private function generateGiftCardCode()
    {
        do {
            $code = 'GC' . rand(10000000000000, 99999999999999);
        } while (GiftCard::where('code', $code)->exists());

        return $code;
    }

    private function setPayPalConfig()
    {
        $credential = Credential::where('gateway', 'Paypal')->first();

        if (!$credential || !$credential->client_id || !$credential->client_secret) {
            throw new \Exception('PayPal credentials not configured');
        }

        config([
            'paypal.mode' => $credential->mode,
            'paypal.sandbox.client_id' => $credential->client_id,
            'paypal.sandbox.client_secret' => $credential->client_secret,
            'paypal.live.client_id' => $credential->client_id,
            'paypal.live.client_secret' => $credential->client_secret,
        ]);
    }

    public function checkout()
    {
        $this->seo(
            'Checkout | Proper Takeaways',
            'Complete your Proper Takeaways order securely — add items to your cart before checking out.'
        );
        SEOMeta::setRobots('noindex, follow');
        return view('frontend.checkout');
    }

    public function validatePromoCode(Request $request)
    {
        $request->validate([
            'code' => 'required|string|uppercase',
            'subtotal' => 'required|numeric|min:0'
        ]);

        $code = $request->code;
        $subtotal = $request->subtotal;
        $userId = auth()->id();

        $giftCard = GiftCard::where('code', $code)->first();
        
        if ($giftCard) {
            if (!$giftCard->is_active) {
                return response()->json(['message' => 'This gift card is inactive'], 400);
            }
            if ($giftCard->status === 'expired') {
                return response()->json(['message' => 'This gift card has expired'], 400);
            }
            if ($giftCard->status === 'used') {
                return response()->json(['message' => 'This gift card has already been used'], 400);
            }
            if ($giftCard->expires_at && $giftCard->expires_at < now()) {
                return response()->json(['message' => 'This gift card has expired'], 400);
            }

            $discount_amount = min($giftCard->balance, $subtotal);

            return response()->json([
                'valid' => true,
                'type' => 'gift_card',
                'discount_amount' => (float) $discount_amount,
                'code_data' => [
                    'id' => $giftCard->id,
                    'code' => $giftCard->code,
                    'balance' => (float) $giftCard->balance
                ]
            ], 200);
        }

        $coupon = Coupon::where('code', $code)->first();

        if (!$coupon) {
            return response()->json(['message' => 'Invalid coupon or gift card code'], 404);
        }

        if (!$coupon->is_active) {
            return response()->json(['message' => 'This coupon is inactive'], 400);
        }

        if ($coupon->start_date && $coupon->start_date > now()) {
            return response()->json(['message' => 'This coupon is not yet active'], 400);
        }

        if ($coupon->end_date && $coupon->end_date < now()) {
            return response()->json(['message' => 'This coupon has expired'], 400);
        }

        if ($coupon->max_uses && $coupon->used_count >= $coupon->max_uses) {
            return response()->json(['message' => 'This coupon has reached its maximum usage limit'], 400);
        }

        // Check max uses per user
        if ($coupon->max_uses_per_user && $userId) {
            $userUsage = CouponUsage::where('coupon_id', $coupon->id)
                ->where('user_id', $userId)
                ->first();
            
            if ($userUsage && $userUsage->usage_count >= $coupon->max_uses_per_user) {
                return response()->json([
                    'message' => 'You have reached the maximum usage limit for this coupon'
                ], 400);
            }
        }

        if ($coupon->is_birthday_voucher && $userId) {
            $birthdayVoucherUsage = $coupon->users()
                ->where('user_id', $userId)
                ->first();
            
            if ($birthdayVoucherUsage && $birthdayVoucherUsage->pivot->used_count > 0) {
                return response()->json([
                    'message' => 'You have already used this birthday voucher'
                ], 400);
            }
        }

        if ($coupon->min_order_amount > 0 && $subtotal < $coupon->min_order_amount) {
            return response()->json([
                'message' => 'Minimum order amount of £' . number_format($coupon->min_order_amount, 2) . ' required'
            ], 400);
        }

        $discount_amount = 0;
        
        if ($coupon->discount_type === 'percent') {
            $discount_amount = ($subtotal * $coupon->discount_value) / 100;
        } else {
            $discount_amount = $coupon->discount_value;
        }

        return response()->json([
            'valid' => true,
            'type' => 'coupon',
            'discount_amount' => (float) $discount_amount,
            'code_data' => [
                'id' => $coupon->id,
                'code' => $coupon->code,
                'discount_type' => $coupon->discount_type,
                'discount_value' => $coupon->discount_value
            ]
        ], 200);
    }

    public function placeOrder(Request $request)
    {
        $shopState = $this->checkShopOpen();
        if (!$shopState['open']) {
            return response()->json([
                'success' => false,
                'message' => $shopState['message'],
            ], 403);
        }

        if ($request->input('delivery.type') === 'delivery') {
            $request->validate([
                'address' => 'required|string|max:255',
                'city' => 'required|string|max:100',
                'delivery.postcode' => 'required|string|max:20',
            ]);
        }

        $request->validate([
            'customer.firstName' => ['required', 'string', 'max:100', 'regex:/^[a-zA-Z\s\'-]+$/'],
            'customer.lastName' => ['required', 'string', 'max:100', 'regex:/^[a-zA-Z\s\'-]+$/'],
            'customer.email' => ['required', 'string', 'email:rfc,dns', 'max:255'],
            'customer.phone' => ['required', 'string', 'regex:/^(?:\+44\s?|0)[0-9\s]{9,11}$/'],
            'delivery.type' => 'required|in:delivery,collection',
            'delivery.time' => 'required|string',
            'cart' => 'required|array|min:1',
            'cart.*.productId' => 'required|integer|exists:products,id',
            'cart.*.quantity' => 'required|integer|min:1|max:999',
            'cart.*.type' => 'nullable|string',
            'cart.*.variantId' => 'nullable|integer',
            'cart.*.skuRef' => 'nullable|string|max:64',
            'cart.*.mealDeal' => 'nullable|boolean',
            'cart.*.options' => 'nullable|array',
            'paymentMethod' => 'required|in:cash,stripe,paypal',
            'pointsToUse' => 'nullable|integer|min:0',
            'promoCode' => 'nullable|string|max:100',
            'notes' => 'nullable|string|max:1000',
        ]);

        $customer = $request->input('customer');
        $email = $customer['email'];

        try {
            $geoData = Http::timeout(3)->get("http://ip-api.com/json/{$request->ip()}")->json();
        } catch (\Throwable $e) {
            // Geo lookup is optional metadata; never let a third-party outage block an order.
            \Log::warning('Geo lookup failed during checkout: ' . $e->getMessage());
            $geoData = [];
        }

        $metaData = [
            'ip'         => $request->ip(),
            'user_agent' => $request->userAgent(),
            'country'    => $geoData['country'] ?? null,
            'city'       => $geoData['city'] ?? null,
            'isp'        => $geoData['isp'] ?? null,
            'is_proxy'   => $geoData['proxy'] ?? false,
        ];
    
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return response()->json(['message' => 'Invalid email'], 400);
        }

        $domain = substr(strrchr($email, "@"), 1);

        if (!checkdnsrr($domain, "MX")) {
            return response()->json(['message' => 'Email domain not valid'], 400);
        }

        $delivery = $request->input('delivery');
        $cart = $request->input('cart');
        $paymentMethod = $request->input('paymentMethod');
        $pointsToUse = (int)($request->input('pointsToUse') ?? 0);
        $promoCode = $request->input('promoCode');
        $address = $request->input('address');
        $address2 = $request->input('address2');
        $city = $request->input('city');
        $notes = $request->input('notes');

        $subtotal = 0;
        $cartItems = [];

        foreach ($cart as $item) {
            $product = Product::find($item['productId']);
            
            if (!$product) {
                return response()->json([
                    'success' => false,
                    'message' => 'Product not found'
                ], 400);
            }

            $variant = $this->resolveOrderVariant($product, $item);
            $itemPrice = $variant ? (float) $variant->price : (float) $product->price;
            $optionPrice = 0;

            if (!empty($item['options'])) {
                foreach ($item['options'] as $optionName => $optionValues) {
                    foreach ($optionValues as $opt) {
                        $optionItem = $this->findOrderOptionItem($product, $variant, $opt);

                        if ($optionItem) {
                            $optionPrice += (float) $optionItem->override_price;
                        }
                    }
                }
            }

            $unitPrice = $itemPrice + $optionPrice;
            $totalItemPrice = $unitPrice * (int)$item['quantity'];
            $subtotal += $totalItemPrice;

            $cartItems[] = [
                'productId' => $item['productId'],
                'product' => $product,
                'quantity' => $item['quantity'],
                'basePrice' => $itemPrice,
                'optionPrice' => $optionPrice,
                'unitPrice' => $unitPrice,
                'totalPrice' => $totalItemPrice,
                'options' => $item['options'] ?? [],
                'variantId' => $variant?->id,
                'variantSku' => $variant?->sku_ref ?: $product->sku_ref,
                'variantName' => $variant?->attribute_name,
                'variantPrice' => $itemPrice,
            ];
        }

        $subtotal = round($subtotal, 2);

        $deliveryCharge = 0;
        if ($delivery['type'] === 'delivery') {
            $postcode = $delivery['postcode'];
            $deliveryData = $this->getDeliveryCharge($postcode);

            if (!$deliveryData['available']) {
                return response()->json([
                    'success' => false,
                    'message' => 'Delivery not available for this postcode'
                ], 400);
            }

            $user = auth()->user();

            if ($user && $user->hasActiveDeliverySubscription()) {
                $deliveryCharge = 0.00;
            } else {
                $deliveryCharge = $deliveryData['charge'];
            }
        }

        $deliveryCharge = round($deliveryCharge, 2);

        $promoDiscount = 0;
        $promoType = null;
        $promoId = null;

        if ($promoCode) {
            $promoValidation = $this->validatePromoCodeBackend($promoCode, $subtotal);
            
            if (!$promoValidation['valid']) {
                return response()->json([
                    'success' => false,
                    'message' => $promoValidation['message']
                ], 400);
            }

            $promoDiscount = $promoValidation['discount_amount'];
            $promoType = $promoValidation['type'];
            $promoId = $promoValidation['code_data']['id'];
        }

        $promoDiscount = round($promoDiscount, 2);

        $pointsDiscount = 0;
        if ($pointsToUse > 0) {
            if (!auth()->check()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Must be logged in to use points'
                ], 400);
            }

            $user = auth()->user();

            // Points can only be redeemed from the second order onwards.
            if ($user->total_orders <= 0 && !$user->orders()->exists()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Points cannot be used on your first order'
                ], 400);
            }

            $userPoints = $user->available_points ?? 0;
            
            if ($pointsToUse > $userPoints) {
                return response()->json([
                    'success' => false,
                    'message' => 'Insufficient points'
                ], 400);
            }

            $redeemRate = (int) config('loyalty.points_per_pound_redeemed', 100);
            $pointsDiscount = round($pointsToUse / $redeemRate, 2);
            
            $remainingTotal = max(0, round($subtotal + $deliveryCharge - $promoDiscount, 2));
            if ($pointsDiscount > $remainingTotal) {
                $pointsDiscount = $remainingTotal;
                // Only deduct the points that were actually spent.
                $pointsToUse = (int) round($pointsDiscount * $redeemRate);
            }
        }

        $pointsDiscount = round($pointsDiscount, 2);

        $total = round($subtotal + $deliveryCharge - $promoDiscount - $pointsDiscount, 2);

        if ($total < 0) {
            $total = 0;
        }

        $blockedCustomerCheck = $this->checkIfBlockedCustomer($email, $request->input('customer.phone'),$domain
        );

        if ($blockedCustomerCheck['isBlocked']) {
            return $this->handleBlockedCustomerOrder(
                $request,
                $blockedCustomerCheck['blockedCustomerId'],
                $total
            );
        }

        $calculationData = [
            'subtotal' => $subtotal,
            'deliveryCharge' => $deliveryCharge,
            'promoDiscount' => $promoDiscount,
            'promoType' => $promoType,
            'promoId' => $promoId,
            'pointsToUse' => $pointsToUse,
            'pointsDiscount' => $pointsDiscount,
            'total' => $total,
            'cartItems' => $cartItems,
            'customer' => $customer,
            'delivery' => $delivery,
            'address' => $address,
            'address2' => $address2,
            'city' => $city,
            'paymentMethod' => $paymentMethod,
            'notes' => $notes,
            'metaData' => $metaData,
        ];

        if ($paymentMethod === 'cash') {
            return $this->processCashOnDelivery($calculationData);
        } elseif ($paymentMethod === 'stripe') {
            return $this->processStripePayment($calculationData);
        } elseif ($paymentMethod === 'paypal') {
            return $this->processPayPalPayment($calculationData);
        }
    }
    
    private function checkIfBlockedCustomer($email, $phone, $domain)
    {
        $blocked = BlockedCustomer::where(function($query) use ($email, $phone, $domain) {
            $query->where('email', $email)
                ->orWhere('phone', $phone)
                ->orWhere('domain', $domain);
        })->first();
    
        if ($blocked) {
            return [
                'isBlocked' => true,
                'blockedCustomerId' => $blocked->id
            ];
        }
    
        return [
            'isBlocked' => false,
            'blockedCustomerId' => null
        ];
    }
    
    private function handleBlockedCustomerOrder(Request $request, $blockedCustomerId, $total)
    {
        $orderData = [
            'customer' => $request->input('customer'),
            'delivery' => $request->input('delivery'),
            'address' => $request->input('address'),
            'address2' => $request->input('address2'),
            'city' => $request->input('city'),

            // ✅ original cart
            'cart' => $request->input('cart'),

            // ✅ final total from calculation
            'summary' => [
                'total' => $total
            ],

            'paymentMethod' => $request->input('paymentMethod'),
            'notes' => $request->input('notes'),
            'timestamp' => now()
        ];

        BlockedCustomerOrder::create([
            'blocked_customer_id' => $blockedCustomerId,
            'email' => $request->input('customer.email'),
            'phone' => $request->input('customer.phone'),
            'order_data' => $orderData
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Order placed successfully',
            'orderNumber' => 'ORD-' . time(),
            'orderId' => 0
        ]);
    }

    private function processStripePayment($calculationData)
    {
        try {
            $stripeCredential = Credential::where('gateway', 'Stripe')->first();

            if (!$stripeCredential || !$stripeCredential->client_secret) {
                return response()->json([
                    'success' => false,
                    'message' => 'Stripe credentials not configured'
                ], 400);
            }

            $payment = Payment::create([
                'user_id' => auth()->id() ?? null,
                'payment_type' => 'order',
                'reference_id' => 0,
                'amount' => $calculationData['total'],
                'currency' => 'GBP',
                'payment_method' => 'stripe',
                'status' => 'pending',
                'metadata' => json_encode($calculationData)
            ]);

            session([
                'active_payment_id' => $payment->id,
                'checkout_data' => $calculationData
            ]);

            Stripe::setApiKey($stripeCredential->client_secret);

            $session = Session::create([
                'payment_method_types' => ['card'],
                'line_items' => [[
                    'price_data' => [
                        'currency' => 'GBP',
                        'product_data' => [
                            'name' => 'Food Order',
                            'description' => 'Restaurant Order'
                        ],
                        'unit_amount' => intval($calculationData['total'] * 100),
                    ],
                    'quantity' => 1,
                ]],
                'mode' => 'payment',
                'success_url' => route('order.payment.success') . '?session_id={CHECKOUT_SESSION_ID}',
                'cancel_url' => route('order.payment.cancel'),
                'customer_email' => $calculationData['customer']['email'],
                'metadata' => ['payment_id' => $payment->id]
            ]);

            $payment->update([
                'transaction_id' => $session->id
            ]);

            return response()->json([
                'success' => true,
                'redirectUrl' => $session->url
            ]);

        } catch (\Exception $e) {
            \Log::error('Stripe Payment Error: ' . $e->getMessage());
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to create payment session'
            ], 400);
        }
    }

    private function processPayPalPayment($calculationData)
    {
        try {
            $payment = Payment::create([
                'user_id' => auth()->id() ?? null,
                'payment_type' => 'order',
                'reference_id' => 0,
                'amount' => $calculationData['total'],
                'currency' => 'GBP',
                'payment_method' => 'paypal',
                'status' => 'pending',
                'metadata' => json_encode($calculationData)
            ]);

            session([
                'active_payment_id' => $payment->id,
                'checkout_data' => $calculationData
            ]);

            $this->setPayPalConfig();

            $provider = new \Srmklive\PayPal\Services\PayPal;
            $provider->setApiCredentials(config('paypal'));
            $provider->getAccessToken();

            $response = $provider->createOrder([
                "intent" => "CAPTURE",
                "application_context" => [
                    "return_url" => route('order.payment.success'),
                    "cancel_url" => route('order.payment.cancel'),
                ],
                "purchase_units" => [
                    [
                        "amount" => [
                            "currency_code" => "GBP",
                            "value" => number_format($calculationData['total'], 2, '.', '')
                        ]
                    ]
                ]
            ]);

            if (!isset($response['id']) || $response['id'] == null) {
                throw new \Exception($response['message'] ?? 'Failed to create PayPal order');
            }

            $payment->update([
                'transaction_id' => $response['id']
            ]);

            foreach ($response['links'] as $link) {
                if ($link['rel'] == 'approve') {
                    return response()->json([
                        'success' => true,
                        'redirectUrl' => $link['href']
                    ]);
                }
            }

            throw new \Exception('PayPal approval link not found');

        } catch (\Exception $e) {
            \Log::error('PayPal Payment Error: ' . $e->getMessage());
            
            return response()->json([
                'success' => false,
                'message' => 'PayPal error: ' . $e->getMessage()
            ], 400);
        }
    }

    public function orderPaymentSuccess(Request $request)
    {
        $paymentId = session('active_payment_id');
        $calculationData = session('checkout_data');

        if (!$paymentId || !$calculationData) {
            return view('frontend.payment-error', ['message' => 'Invalid payment session']);
        }

        $payment = Payment::find($paymentId);
        
        if (!$payment) {
            return view('frontend.payment-error', ['message' => 'Payment not found']);
        }

        try {
            if ($payment->payment_method === 'stripe') {
                $sessionId = $request->input('session_id');
                if (!$sessionId) {
                    throw new \Exception('Session ID missing');
                }
                $this->handleStripeOrderPayment($payment, $sessionId);
            } elseif ($payment->payment_method === 'paypal') {
                $token = $request->input('token');
                $this->handlePayPalOrderPayment($payment, $token);
            }

            $order = $this->createOrder($calculationData);
            $payment->update([
                'status' => 'completed',
                'reference_id' => $order->id,
            ]);
            $this->sendToHubRise($order, $calculationData);
            session()->forget(['active_payment_id', 'checkout_data']);

            if ($payment->status === 'completed' && $payment->reference_id) {
            $order = Order::find($payment->reference_id);
            if ($order) {

            return view('frontend.payment-success', [
                'order' => $order,
                'orderNumber' => $order->order_number,
                'orderId' => $order->id
            ]);

            }
            }

        } catch (\Exception $e) {
            \Log::error('Order Payment Success Error: ' . $e->getMessage());
            return view('frontend.payment-error', ['message' => $e->getMessage()]);
        }
    }

    public function orderPaymentCancel()
    {
        $paymentId = session('active_payment_id');
        
        if ($paymentId) {
            Payment::where('id', $paymentId)->update(['status' => 'failed']);
        }

        session()->forget(['active_payment_id', 'checkout_data']);
        
        return view('frontend.payment-cancelled');
    }

    private function handleStripeOrderPayment($payment, $sessionId)
    {
        $stripeCredential = Credential::where('gateway', 'Stripe')->first();

        if (!$stripeCredential || !$stripeCredential->client_secret) {
            throw new \Exception('Stripe credentials not configured');
        }

        Stripe::setApiKey($stripeCredential->client_secret);
        
        $session = Session::retrieve($sessionId);
        
        if ($session->payment_status !== 'paid') {
            throw new \Exception('Stripe payment not confirmed');
        }
    }

    private function handlePayPalOrderPayment($payment, $token)
    {
        if (!$token) {
            throw new \Exception('PayPal token missing');
        }

        $this->setPayPalConfig();

        $provider = new \Srmklive\PayPal\Services\PayPal;
        $provider->setApiCredentials(config('paypal'));
        $provider->getAccessToken();
        
        $response = $provider->capturePaymentOrder($token);

        if (!isset($response['status']) || $response['status'] !== 'COMPLETED') {
            throw new \Exception($response['message'] ?? 'PayPal payment capture failed');
        }
    }

    private function processCashOnDelivery($calculationData)
    {
        try {
            $order = $this->createOrder($calculationData);

            $this->sendToHubRise($order, $calculationData);

            return response()->json([
                'success' => true,
                'orderNumber' => $order->order_number,
                'orderId' => $order->id
            ]);

        } catch (\Exception $e) {
            \Log::error('Cash Order Error: ' . $e->getMessage());
            
            return response()->json([
                'success' => false,
                'message' => 'Error placing order: ' . $e->getMessage()
            ], 400);
        }
    }

    private function createOrder($calculationData)
    {
        return DB::transaction(function () use ($calculationData) {
            $orderNumber = 'ORD-' . time() . '-' . rand(1000, 9999);
            $user = auth()->user();

            $order = Order::create([
                'user_id' => $user ? $user->id : null,
                'order_number' => $orderNumber,
                'customer_type' => $user ? 'authenticated' : 'guest',
                'first_name' => $calculationData['customer']['firstName'],
                'last_name' => $calculationData['customer']['lastName'],
                'email' => $calculationData['customer']['email'],
                'phone' => $calculationData['customer']['phone'],
                'address_1' => $calculationData['address'],
                'address_2' => $calculationData['address2'],
                'city' => $calculationData['city'],
                'postcode' => $calculationData['delivery']['postcode'] ?? null,
                'delivery_type' => $calculationData['delivery']['type'],
                'time' => $calculationData['delivery']['time'],
                'subtotal' => $calculationData['subtotal'],
                'delivery_charge' => $calculationData['deliveryCharge'],
                'coupon_discount' => $calculationData['promoType'] === 'coupon' ? $calculationData['promoDiscount'] : 0,
                'coupon_id' => $calculationData['promoType'] === 'coupon' ? $calculationData['promoId'] : null,
                'gift_card_discount' => $calculationData['promoType'] === 'gift_card' ? $calculationData['promoDiscount'] : 0,
                'gift_card_id' => $calculationData['promoType'] === 'gift_card' ? $calculationData['promoId'] : null,
                'points_used' => $calculationData['pointsDiscount'],
                'total' => $calculationData['total'],
                'payment_method' => $calculationData['paymentMethod'],
                'payment_status' => 'pending',
                'status' => 'pending',
                'notes' => $calculationData['notes'],
                'hubrise_order_id' => null,
                'payment_transaction_id' => null,
                'meta_data' => json_encode($calculationData['metaData']),
            ]);

            if ($user) {
                $user->increment('total_orders');
                $user->update(['last_order_date' => now()]);
            }

            foreach ($calculationData['cartItems'] as $item) {
                $orderItem = OrderItem::create([
                    'order_id' => $order->id,
                    'product_id' => $item['productId'],
                    'product_name' => $item['product']->title,
                    'sku_ref' => $item['variantSku'] ?? $item['product']->sku_ref,
                    'quantity' => $item['quantity'],
                    'price' => $item['unitPrice'],
                    'total' => $item['totalPrice']
                ]);

                if (!empty($item['options'])) {
                    foreach ($item['options'] as $optionName => $optionValues) {
                        foreach ($optionValues as $opt) {
                            OrderItemOption::create([
                                'order_item_id' => $orderItem->id,
                                'option_list_name' => $optionName,
                                'option_name' => $opt['title'],
                                'option_ref' => $opt['hubriseOptionRef'] ?? null,
                                'price' => $opt['price'] ?? 0
                            ]);
                        }
                    }
                }
            }

            return $order;
        });
    }

    /**
     * Resolve the ordered variant for a cart item: explicit variantId first,
     * then the recorded SKU ref (order-again / direct adds), then the legacy
     * saved-cart meal-deal flag, then the default variant.
     */
    private function resolveOrderVariant(Product $product, array $item): ?ProductVariant
    {
        $variants = $product->activeVariants()->orderBy('sort_order')->get();

        if ($variants->isEmpty()) {
            return null;
        }

        if (!empty($item['variantId'])) {
            $variant = $variants->firstWhere('id', (int) $item['variantId']);
            if ($variant) {
                return $variant;
            }
        }

        // Legacy saved carts carry the default SKU in skuRef plus the
        // meal-deal flag, so the flag must win over skuRef. New carts
        // always send variantId (handled above) or the recorded SKU
        // with no flag (order-again), which falls through to skuRef.
        if (!empty($item['mealDeal'])) {
            $variant = $variants->firstWhere('attribute_type', 'meal_deal');
            if ($variant) {
                return $variant;
            }
        }

        if (!empty($item['skuRef'])) {
            $variant = $variants->firstWhere('sku_ref', trim((string) $item['skuRef']));
            if ($variant) {
                return $variant;
            }
        }

        return $variants->firstWhere('is_default', true) ?: $variants->first();
    }

    /**
     * Find the priced option item for a cart option within this product's
     * own option groups (shared groups, or groups for the selected variant).
     */
    private function findOrderOptionItem(Product $product, ?ProductVariant $variant, array $opt): ?ProductOptionItem
    {
        $ref = $opt['hubriseOptionRef'] ?? null;

        if ($ref === null || $ref === '') {
            return null;
        }

        $scoped = ProductOptionItem::where('hubrise_option_ref', $ref)
            ->whereHas('productOption', function ($q) use ($product, $variant) {
                $q->where('product_id', $product->id)
                    ->where(function ($qq) use ($variant) {
                        $qq->whereNull('variant_id');
                        if ($variant) {
                            $qq->orWhere('variant_id', $variant->id);
                        }
                    });
            });

        if (!empty($opt['productId'])) {
            $byProduct = (clone $scoped)->where('product_id', $opt['productId'])->first();
            if ($byProduct) {
                return $byProduct;
            }
        }

        return $scoped->first();
    }

    private function pushOrderToHubRise($order, $calculationData)
    {
        $accessToken = config('services.hubrise.access_token');
        $locationId  = config('services.hubrise.location_id');

        if (!$accessToken || !$locationId) {
            throw new \Exception('HubRise credentials not configured');
        }

        $items = [];
        foreach ($calculationData['cartItems'] as $item) {
            $itemData = [
                'product_name' => $item['product']->title,
                'sku_ref' => $item['variantSku'] ?? $item['product']->sku_ref,
                // HubRise item price is the SKU price only, excluding options
                // (option prices are sent per-option below).
                'price' => number_format((float) ($item['variantPrice'] ?? $item['product']->price), 2, '.', '') . ' GBP',
                'quantity' => $item['quantity'],
                'options' => []
            ];

            if (!empty($item['variantName'])) {
                $itemData['sku_name'] = $item['variantName'];
            }

            if (!empty($item['options'])) {
                $aggregated = [];
                foreach ($item['options'] as $optionName => $optionValues) {
                    foreach ($optionValues as $opt) {
                        $price = number_format((float) ($opt['price'] ?? 0), 2, '.', '');
                        $key = $optionName . "\0" . (string) ($opt['hubriseOptionRef'] ?? '') . "\0" . ($opt['title'] ?? '') . "\0" . $price;
                        if (!isset($aggregated[$key])) {
                            $aggregated[$key] = [
                                'option_list_name' => $optionName,
                                'name' => $opt['title'],
                                'ref' => (string) ($opt['hubriseOptionRef'] ?? ''),
                                'price' => $price . ' GBP',
                                'quantity' => 0,
                            ];
                        }
                        $aggregated[$key]['quantity']++;
                    }
                }
                $itemData['options'] = array_values($aggregated);
            }

            $items[] = $itemData;
        }

        $paymentRef = 'CASH';
        $paymentName = 'Cash on Delivery';
        
        if ($calculationData['paymentMethod'] === 'stripe') {
            $paymentRef = 'STRIPE';
            $paymentName = 'Stripe';
        } elseif ($calculationData['paymentMethod'] === 'paypal') {
            $paymentRef = 'PAYPAL';
            $paymentName = 'PayPal';
        }

        $rawTime = $calculationData['delivery']['time'] ?? null;
        $isAsap = is_string($rawTime) && strtoupper(trim($rawTime)) === 'ASAP';

        if ($isAsap) {
            $expectedTime = \Carbon\Carbon::now();
        } elseif ($rawTime) {
            $firstTime = trim(explode('-', $rawTime)[0]);
            $parsed = \Carbon\Carbon::createFromFormat('h:i A', $firstTime);

            $now = \Carbon\Carbon::now();
            $expectedTime = $now->copy()->setTime($parsed->hour, $parsed->minute, 0);

            if ($expectedTime->lt($now)) {
                $expectedTime->addDay();
            }
        } else {
            $expectedTime = \Carbon\Carbon::now();
        }

        $hubRisePayload = [
            'status' => 'new',
            'channel' => 'Website',
            'service_type' => $calculationData['delivery']['type'],
            'service_type_ref' => $calculationData['delivery']['type'] === 'delivery' ? '9' : '10',
            'expected_time' => $expectedTime->toIso8601String(),
            'asap' => $isAsap,
            'items' => $items,
            'payments' => [
                [
                    'name' => $paymentName,
                    'ref' => $paymentRef,
                    'amount' => $calculationData['paymentMethod'] === 'cash' ? '0.00 GBP' : number_format($calculationData['total'], 2, '.', '') . ' GBP'
                ]
            ],
            'customer' => [
                'first_name' => $calculationData['customer']['firstName'],
                'last_name' => $calculationData['customer']['lastName'],
                'email' => $calculationData['customer']['email'],
                'phone' => $calculationData['customer']['phone'],
                'address_1' => $calculationData['address'],
                'address_2' => $calculationData['address2'],
                'city' => $calculationData['city'],
                'postal_code' => $calculationData['delivery']['postcode'] ?? null
            ]
        ];

        if ($calculationData['notes']) {
            $hubRisePayload['customer_notes'] = $calculationData['notes'];
        }

        if ($calculationData['deliveryCharge'] > 0) {
            $hubRisePayload['charges'] = [
                [
                    'name' => 'Delivery',
                    'price' => number_format($calculationData['deliveryCharge'], 2, '.', '') . ' GBP'
                ]
            ];
        }

        if ($calculationData['promoType'] === 'coupon' && $calculationData['promoDiscount'] > 0) {
            $hubRisePayload['discounts'] = [
                [
                    'name' => 'Coupon',
                    'price_off' => number_format($calculationData['promoDiscount'], 2, '.', '') . ' GBP'
                ]
            ];
        } elseif ($calculationData['promoType'] === 'gift_card' && $calculationData['promoDiscount'] > 0) {
            $hubRisePayload['discounts'] = [
                [
                    'name' => 'Gift Card',
                    'price_off' => number_format($calculationData['promoDiscount'], 2, '.', '') . ' GBP'
                ]
            ];
        }

        if ($calculationData['pointsDiscount'] > 0) {
            if (!isset($hubRisePayload['discounts'])) {
                $hubRisePayload['discounts'] = [];
            }
            $hubRisePayload['discounts'][] = [
                'name' => 'Points Redeemed',
                'price_off' => number_format($calculationData['pointsDiscount'], 2, '.', '') . ' GBP'
            ];
        }

        $response = Http::withHeaders([
            'X-Access-Token' => $accessToken,
            'Content-Type' => 'application/json'
        ])->post(
            "https://api.hubrise.com/v1/locations/{$locationId}/orders",
            $hubRisePayload
        );

        if (!$response->successful()) {
            throw new \Exception('Failed to create order in HubRise: ' . $response->body());
        }

        $hubRiseData = $response->json();
        $hubRiseOrderId = $hubRiseData['id'] ?? null;

        $order->update([
            'hubrise_order_id' => $hubRiseOrderId,
            'status' => 'pending'
        ]);

        \Log::info('Order pushed to HubRise', [
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'hubrise_order_id' => $hubRiseOrderId,
        ]);
    }

    /**
     * Push the order to HubRise, then finalize local side effects.
     * A HubRise outage must never stop the confirmation email or points.
     */
    private function sendToHubRise($order, $calculationData)
    {
        try {
            $this->pushOrderToHubRise($order, $calculationData);
        } catch (\Throwable $e) {
            \Log::error('HubRise order push failed', [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'message' => $e->getMessage(),
            ]);
        }

        try {
            $this->allocateOrderResources($order, $calculationData);
        } catch (\Throwable $e) {
            \Log::error('Order resource allocation failed', [
                'order_id' => $order->id,
                'message' => $e->getMessage(),
            ]);
        }

        $this->sendOrderConfirmationEmail($order);
    }

    private function allocateOrderResources($order, $calculationData)
    {
        if ($calculationData['promoType'] === 'gift_card' && $calculationData['promoId']) {
            $giftCard = GiftCard::find($calculationData['promoId']);
            if ($giftCard) {
                $newBalance = $giftCard->balance - $calculationData['promoDiscount'];
                
                $giftCard->update([
                    'balance' => $newBalance,
                    'status' => $newBalance <= 0 ? 'used' : 'new',
                    'order_id' => $order->id,
                    'redeemed_by' => auth()->id(),
                    'redeemed_at' => now()
                ]);
            }
        }

        if ($order->coupon_id) {
            $coupon = Coupon::find($order->coupon_id);
            if ($coupon) {
                $coupon->increment('used_count');
                
                if ($coupon->is_birthday_voucher && $order->user_id) {
                    $coupon->users()->updateExistingPivot($order->user_id, [
                        'used_count' => 1
                    ]);
                } elseif ($order->user_id) {
                    CouponUsage::updateOrCreate(
                        [
                            'coupon_id' => $coupon->id,
                            'user_id' => $order->user_id
                        ],
                        [
                            'usage_count' => \DB::raw('usage_count + 1')
                        ]
                    );
                }
            }
        }

        if ($order->user_id && $calculationData['pointsToUse'] > 0) {
            UserPoint::create([
                'user_id' => $order->user_id,
                'order_id' => $order->id,
                'point' => -$calculationData['pointsToUse']
            ]);
        }

        if ($order->user_id) {
            $pointsEarned = floor($order->total) * (int) config('loyalty.points_per_pound_earned', 10);
            
            $orderCount = Order::where('user_id', $order->user_id)->count();
            if ($orderCount === 1) {
                $user = User::find($order->user_id);
                if ($user->referred_by) {
                    $referrer = User::find($user->referred_by);
                    UserPoint::create([
                        'user_id' => $referrer->id,
                        'order_id' => $order->id,
                        'source' => 'referral_first_order_bonus',
                        'point' => config('loyalty.referral_first_order_bonus', 100),
                        'description' => 'First order bonus from referral: ' . $user->name,
                    ]);
                }
            }
            
            UserPoint::create([
                'user_id' => $order->user_id,
                'order_id' => $order->id,
                'point' => $pointsEarned
            ]);
        }
    }

    private function getDeliveryCharge($postcode)
    {
        $centerLatitude = 53.223912;
        $centerLongitude = -0.532985;
        $deliveryRadius = 4;

        try {
            $response = Http::timeout(5)->get('https://api.postcodes.io/postcodes/' . $postcode);
            
            if (!$response->successful()) {
                return ['available' => false];
            }

            $data = $response->json();
            $latitude = $data['result']['latitude'];
            $longitude = $data['result']['longitude'];

            $lat1Rad = deg2rad($centerLatitude);
            $lon1Rad = deg2rad($centerLongitude);
            $lat2Rad = deg2rad($latitude);
            $lon2Rad = deg2rad($longitude);

            $dlat = $lat2Rad - $lat1Rad;
            $dlon = $lon2Rad - $lon1Rad;

            $a = sin($dlat / 2) ** 2 +
                cos($lat1Rad) * cos($lat2Rad) *
                sin($dlon / 2) ** 2;

            $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
            $distance = 3959 * $c;

            if ($distance <= $deliveryRadius) {
                $charge = 2.00;

                return [
                    'available' => true,
                    'charge' => $charge,
                    'distance' => $distance
                ];
            }

            return ['available' => false];

        } catch (\Exception $e) {
            return ['available' => false];
        }
    }

    private function validatePromoCodeBackend($code, $subtotal)
    {
        $giftCard = GiftCard::where('code', strtoupper($code))->first();
        
        if ($giftCard) {
            if (!$giftCard->is_active) {
                return ['valid' => false, 'message' => 'This gift card is inactive'];
            }
            if ($giftCard->status === 'used') {
                return ['valid' => false, 'message' => 'This gift card has already been used'];
            }
            if ($giftCard->expires_at && $giftCard->expires_at < now()) {
                return ['valid' => false, 'message' => 'This gift card has expired'];
            }

            $discount = min($giftCard->balance, $subtotal);

            return [
                'valid' => true,
                'type' => 'gift_card',
                'discount_amount' => $discount,
                'code_data' => ['id' => $giftCard->id, 'code' => $giftCard->code]
            ];
        }

        $coupon = Coupon::where('code', strtoupper($code))->first();

        if (!$coupon) {
            return ['valid' => false, 'message' => 'Invalid coupon or gift card code'];
        }

        if (!$coupon->is_active) {
            return ['valid' => false, 'message' => 'This coupon is inactive'];
        }

        if ($coupon->end_date && $coupon->end_date < now()) {
            return ['valid' => false, 'message' => 'This coupon has expired'];
        }

        if ($coupon->max_uses && $coupon->used_count >= $coupon->max_uses) {
            return ['valid' => false, 'message' => 'This coupon has reached its maximum usage limit'];
        }

        if ($coupon->min_order_amount > 0 && $subtotal < $coupon->min_order_amount) {
            return ['valid' => false, 'message' => 'Minimum order amount of £' . number_format($coupon->min_order_amount, 2) . ' required'];
        }

        $discount = 0;
        if ($coupon->discount_type === 'percent') {
            $discount = ($subtotal * $coupon->discount_value) / 100;
        } else {
            $discount = $coupon->discount_value;
        }

        return [
            'valid' => true,
            'type' => 'coupon',
            'discount_amount' => $discount,
            'code_data' => ['id' => $coupon->id, 'code' => $coupon->code, 'discount_type' => $coupon->discount_type, 'discount_value' => $coupon->discount_value]
        ];
    }

    public function orderConfirmation($orderNumber)
    {
        $order = Order::with(['items.options'])->where('order_number', $orderNumber)->first();

        if (!$order) {
            return redirect('/')->with('error', 'Order not found');
        }

        return view('frontend.order-confirmation', compact('order'));
    }

    private function sendOrderConfirmationEmail($order)
    {
        try {
            Mail::to($order->email)->send(new OrderConfirmationMail($order));
        } catch (\Throwable $e) {
            \Log::error('Order confirmation email failed', [
                'order_id' => $order->id,
                'email' => $order->email,
                'message' => $e->getMessage(),
            ]);
        }
    }

    public function setupHubRiseCallback()
    {
        try {
            $accessToken = config('services.hubrise.access_token');

            if (!$accessToken) {
                return response()->json([
                    'success' => false,
                    'message' => 'HUBRISE_ACCESS_TOKEN not configured'
                ], 500);
            }

            $response = Http::withHeaders([
                'X-Access-Token' => $accessToken,
                'Content-Type' => 'application/json'
            ])->post(
                "https://api.hubrise.com/v1/callback",
                [
                    'url' => url('/hubrise-webhook'),
                    'events' => [
                        'order' => ['update']
                    ]
                ]
            );

            $data = $response->json();

            return response()->json([
                'success' => true,
                'message' => 'HubRise callback configured successfully',
                'webhook_url' => url('/hubrise-webhook'),
                'response' => $data
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error setting up callback: ' . $e->getMessage()
            ], 500);
        }
    }

    public function hubRiseOrderCallback(Request $request)
    {
        try {
            $data = $request->json()->all();

            $resourceType = $data['resource_type'] ?? null;
            $eventType = $data['event_type'] ?? null;
            $hubRiseOrderId = $data['order_id'] ?? null;
            $newState = $data['new_state'] ?? [];
            $orderStatus = $newState['status'] ?? null;

            if ($resourceType !== 'order' || $eventType !== 'update') {
                return response()->json(['success' => true], 200);
            }

            if (!$hubRiseOrderId || !$orderStatus) {
                return response()->json(['success' => true], 200);
            }

            $order = Order::where('hubrise_order_id', $hubRiseOrderId)->first();

            if (!$order) {
                return response()->json(['success' => true], 200);
            }

            $statusMap = [
                'new' => 'pending',
                'accepted' => 'confirmed',
                'in_preparation' => 'preparing',
                'ready' => 'ready',
                'in_delivery' => 'confirmed',
                'delivered' => 'delivered',
                'completed' => 'delivered',
                'cancelled' => 'cancelled',
                'rejected' => 'cancelled',
                'delivery_failed' => 'cancelled',
            ];

            $newLocalStatus = $statusMap[$orderStatus] ?? $orderStatus;
            $order->update(['status' => $newLocalStatus]);

            if (in_array($orderStatus, ['cancelled', 'rejected'])) {
                $this->reverseOrderResources($order);
            }

            return response()->json(['success' => true], 200);

        } catch (\Exception $e) {
            \Log::error('HubRise callback error: ' . $e->getMessage(), $request->all());
            return response()->json(['success' => false], 200);
        }
    }

    private function reverseOrderResources($order)
    {
        if ($order->gift_card_id) {
            $giftCard = GiftCard::find($order->gift_card_id);
            if ($giftCard) {
                $giftCard->update([
                    'balance' => $giftCard->balance + $order->gift_card_discount,
                    'status' => 'new',
                    'redeemed_by' => null,
                    'redeemed_at' => null,
                    'order_id' => null
                ]);
            }
        }

        if ($order->coupon_id && $order->user_id) {
            $coupon = Coupon::find($order->coupon_id);
            if ($coupon) {
                $coupon->update([
                    'used_count' => max(0, $coupon->used_count - 1)
                ]);

                if ($coupon->is_birthday_voucher) {
                    $coupon->users()->updateExistingPivot($order->user_id, [
                        'used_count' => 0
                    ]);
                } else {
                    CouponUsage::where([
                        'coupon_id' => $coupon->id,
                        'user_id' => $order->user_id
                    ])->decrement('usage_count');
                }
            }
        }

        if ($order->user_id) {
            if ($order->points_used > 0) {
                UserPoint::where('order_id', $order->id)
                    ->where('point', '<', 0)
                    ->delete();
            }

            UserPoint::where('order_id', $order->id)
                ->where('user_id', $order->user_id)
                ->where('point', '>', 0)
                ->delete();
        }
    }

    public function findUs()
    {
        $menu = Master::firstOrCreate(['name' => 'find-us']);
        $this->seo(
            $menu->meta_title ?: 'Find Us | Proper Takeaways',
            $menu->meta_description ?: 'Find Proper Takeaways at 11 Clifton Street, Lincoln LN5 8LQ — view our location, opening hours and contact details.',
            $menu->meta_keywords,
            $menu->meta_image ? asset('uploads/meta_image/' . $menu->meta_image) : null
        );
        return view('frontend.find-us');
    }

    public function contact()
    {
        $menu = Master::firstOrCreate(['name' => 'contact']);
        $this->seo(
            $menu->meta_title ?: 'Contact | Proper Takeaways',
            $menu->meta_description ?: 'Contact Proper Takeaways in Lincoln — send us a message about your order, catering or feedback and we will get back to you promptly.',
            $menu->meta_keywords,
            $menu->meta_image ? asset('uploads/meta_image/' . $menu->meta_image) : null
        );
      return view('frontend.contact');
    }

    public function storeContact(Request $request)
    {
        $request->validate([
            'name'    => 'required|string|min:2|max:100',
            'email'   => 'required|email|max:50',
            'phone'   => ['required', 'regex:/^(?:\+44|0)(?:7\d{9}|1\d{9}|2\d{9}|3\d{9})$/'],
            'company' => 'nullable|string|max:100',
            'message' => 'required|string|max:2000',
        ]);

        $contact = new Contact();
        $contact->name    = $request->input('name');
        $contact->email   = $request->input('email');
        $contact->phone   = $request->input('phone');
        $contact->message = $request->input('message');
        $contact->save();

        $contactEmails = ContactEmail::where('status', 1)->pluck('email');

        foreach ($contactEmails as $contactEmail) {
            Mail::to($contactEmail)->send(new ContactMail($contact));
        }

        return back()->with('success', 'Your message has been sent successfully!');
    }
    
    public function privacyPolicy()
    {
        $companyPrivacy = CompanyDetails::select('privacy_policy')->first();
        $this->seo(
            'Privacy Policy | Proper Takeaways',
            'Read the Proper Takeaways privacy policy to understand how we collect, use and protect your personal information.'
        );
        return view('frontend.privacy', compact('companyPrivacy'));
    }

    public function termsAndConditions()
    {
        $terms = CompanyDetails::select('terms_and_conditions')->first();
        $this->seo(
            'Terms & Conditions | Proper Takeaways',
            'Read the Proper Takeaways terms and conditions covering orders, delivery, payments and use of our website.'
        );
        return view('frontend.terms', compact('terms'));
    }

    public function earnPoints()
    {
        $promotions = CompanyDetails::select('promotions_description')->first();

        if ($promotions && $promotions->promotions_description) {
            $html = preg_replace('/color\s*:\s*#ff5a00/i', 'color:#b45309', $promotions->promotions_description);
            $html = preg_replace_callback('/<(\/?)h[3-6](\s[^>]*)?>/i', function ($m) {
                return '<' . $m[1] . 'h2' . ($m[2] ?? '') . '>';
            }, $html);
            $promotions->promotions_description = $html;
        }

        $this->seo(
            'Earn Points | Proper Takeaways',
            'Earn loyalty points on every order at Proper Takeaways and redeem them for rewards on future orders.'
        );
        return view('frontend.promotions', compact('promotions'));
    }

    private function seo($title = null, $description = null, $keywords = null, $image = null)
    {
        $title = $title ?: 'Proper Takeaways';
        $description = $description ?: 'Proper Takeaways offering a wide range of freshly prepared meals. Enjoy burgers, pizzas, wraps, vegan options, kebabs, bowls, chips, and much more—delivered hot and fast to your door.';

        if ($title) {
            SEOMeta::setTitle($title);
            OpenGraph::setTitle($title);
            Twitter::setTitle($title);
        }

        if ($description) {
            SEOMeta::setDescription($description);
            OpenGraph::setDescription($description);
            Twitter::setDescription($description);
        }

        if ($keywords) {
            SEOMeta::setKeywords($keywords);
        }

        if ($image) {
            OpenGraph::addImage($image);
            Twitter::setImage($image);
        }

        OpenGraph::setUrl(url()->current());
        OpenGraph::setType('website');
        OpenGraph::setSiteName(config('app.name'));
        
        Twitter::setType('summary_large_image');
        
        SEOMeta::setRobots('index, follow');
        SEOMeta::setCanonical(url()->current());
    }

    public function sitemap()
    {
        $urls = [];

        $staticRoutes = [
            '/' => 1.0,
            '/menu' => 0.9,
            '/gift-cards' => 0.8,
            '/our-story' => 0.6,
            '/find-us' => 0.6,
            '/contact' => 0.5,
            '/privacy-policy' => 0.3,
            '/terms-and-conditions' => 0.3,
            '/login' => 0.2,
            '/register' => 0.2,
        ];

        foreach ($staticRoutes as $path => $priority) {
            $urls[] = [
                'loc' => url($path),
                'lastmod' => Carbon::now()->toDateString(),
                'changefreq' => 'weekly',
                'priority' => $priority,
            ];
        }

        return response()
            ->view('frontend.sitemap', compact('urls'))
            ->header('Content-Type', 'application/xml');
    }

    public function facebookCatalog()
    {
        $feed = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $feed .= '<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0">' . "\n";
        $feed .= '<channel>' . "\n";
        $feed .= '<title>' . config('app.name') . ' - Product Catalog</title>' . "\n";
        $feed .= '<link>' . url('/') . '</link>' . "\n";
        $feed .= '<description>Product Catalog Feed for Facebook</description>' . "\n";

        $products = Product::where('status', 1)->get();

        foreach ($products as $product) {
            $feed .= '<item>' . "\n";
            $feed .= '<title>' . htmlspecialchars($product->title) . '</title>' . "\n";
            $feed .= '<description>' . htmlspecialchars(strip_tags($product->short_description)) . '</description>' . "\n";
            $feed .= '<g:link>' . htmlspecialchars(route('product.details', $product->slug)) . '</g:link>' . "\n";
            $feed .= '<g:image_link>' . htmlspecialchars(asset($product->image)) . '</g:image_link>' . "\n";
            $feed .= '<g:price>' . number_format($product->price, 2) . ' GBP</g:price>' . "\n";
            $feed .= '<g:availability>' . ($product->stock_status === 'in_stock' ? 'in stock' : 'out of stock') . '</g:availability>' . "\n";
            $feed .= '</item>' . "\n";
        }

        $feed .= '</channel>' . "\n";
        $feed .= '</rss>';

        return response($feed, 200, [
            'Content-Type' => 'application/xml; charset=utf-8',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }
}
