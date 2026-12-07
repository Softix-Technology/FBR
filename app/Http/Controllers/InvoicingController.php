<?php

namespace App\Http\Controllers;

use App\Models\Buyer;
use App\Models\DraftInvoice;
use App\Models\SaleInvoiceFbr;
use App\Services\FbrApiService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class InvoicingController extends Controller
{
    private $fbrApiService;

    public function __construct(FbrApiService $fbrApiService)
    {
        $this->middleware('auth');
        $this->fbrApiService = $fbrApiService;
    }

    /**
     * Get FBR API service with user context
     */
    private function getFbrApiService()
    {
        $user = Auth::user();
        return $this->fbrApiService->setUser($user);
    }

    /**
     * Display the invoicing form
     */
    public function index()
    {
        $user = Auth::user();

        if (!$user->fbr_access_token) {
            return redirect()->route('profile.edit')
                ->with('warning', 'Please set your FBR Access Token in your profile to use the invoicing system.');
        }
        // dd("WORKING");
        // Load data from FBR API
        $provinces = [];
        $hsCodes = [];
        $uoMs = [];
        $transactionTypes = [];

        try {
            $fbrService = $this->getFbrApiService();

            // Load provinces
            $provincesResult = $fbrService->getProvinceCodes($user->fbr_access_token);
            if ($provincesResult['success']) {
                $provinces = $provincesResult['data'] ?? [];
            }

            // Load HS codes (Item Description Codes)
            $hsCodesResult = $fbrService->getItemDescriptionCodes($user->fbr_access_token);
            if ($hsCodesResult['success']) {
                $hsCodes = $hsCodesResult['data'] ?? [];
            }

            // Load Units of Measurement
            $uoMsResult = $fbrService->getUnitsOfMeasurement($user->fbr_access_token);
            if ($uoMsResult['success']) {
                $uoMs = $uoMsResult['data'] ?? [];
            }

            // Load Transaction Types
            $transactionTypesResult = $fbrService->getTransactionTypeCodes($user->fbr_access_token);
            if ($transactionTypesResult['success']) {
                $transactionTypes = $transactionTypesResult['data'] ?? [];
            }
        } catch (\Exception $e) {
            Log::error('Error loading FBR data', [
                'user_id' => $user->id,
                'error' => $e->getMessage()
            ]);
        }

        $existingProducts = [];
        try {
            $registeredProducts = \App\Models\ProductMaster::where('c_id', $user->c_id)->pluck('prod_name')->filter()->toArray();
            $previousInvoices = \App\Models\SaleInvoiceFbr::where('cid', $user->c_id)->pluck('items');
            $savedDescriptions = [];
            foreach ($previousInvoices as $itemsJson) {
                $itemsArr = is_string($itemsJson) ? json_decode($itemsJson, true) : ($itemsJson ?? []);
                if (is_array($itemsArr)) {
                    foreach ($itemsArr as $item) {
                        if (!empty($item['productDescription'])) {
                            $savedDescriptions[] = trim($item['productDescription']);
                        }
                    }
                }
            }
            $existingProducts = array_values(array_unique(array_filter(array_merge($registeredProducts, $savedDescriptions))));
        } catch (\Exception $e) {
            Log::error('Error fetching existing products', ['error' => $e->getMessage()]);
        }

        return view('invoicing.index', compact('provinces', 'hsCodes', 'uoMs', 'transactionTypes', 'user', 'existingProducts'));
    }

    /**
     * Submit invoice data to FBR
     */
     
    private function cleanAddress($address)
    {
        // Replace new lines with a space
        $address = str_replace(["\n", "\r"], ' ', $address);

        // Remove double commas
        $address = str_replace(",,", ",", $address);

        // Remove extra spaces
        $address = preg_replace('/\s+/', ' ', $address);

        // Trim spaces at start and end
        return trim($address);
    }
    public function submitInvoice(Request $request)
{
    $user = Auth::user();

    if (!$user->fbr_access_token) {
        return response()->json([
            'success' => false,
            'message' => 'FBR Access Token is required. Please update your profile.'
        ], 400);
    }

    try {
        // Get invoice data
     $invoiceData = $request->all();
     $draftId = $request->input('draft_id');
     $buyerMobile = $request->input('buyerMobile');

        // Remove non-FBR fields that leak from the form
    unset($invoiceData['draft_id'], $invoiceData['_token'], $invoiceData['furtherexpense'], $invoiceData['title'], $invoiceData['notes'], $invoiceData['status'], $invoiceData['cid'], $invoiceData['user_id'], $invoiceData['buyerMobile'], $invoiceData['buyer_mobile']);

    // Clean sellerAddress if it exists
    if (!empty($invoiceData['sellerAddress'])) {
        $invoiceData['sellerAddress'] = $this->cleanAddress($invoiceData['sellerAddress']);
    }

    // Clean buyerAddress if needed
    if (!empty($invoiceData['buyerAddress'])) {
        $invoiceData['buyerAddress'] = $this->cleanAddress($invoiceData['buyerAddress']);
    }

foreach ($invoiceData['items'] as &$item) {
    if (isset($item['productDescription'])) {
        $item['productDescription'] = $this->cleanAddress($item['productDescription']);
    }

    // Convert numeric fields and enforce FBR decimal limits (4 for quantity, 2 for amounts)
    if (isset($item['quantity'])) {
        $item['quantity'] = round((float) $item['quantity'], 4);
    }

    if (isset($item['valueSalesExcludingST'])) {
        $item['valueSalesExcludingST'] = round((float) $item['valueSalesExcludingST'], 2);
    }

    if (isset($item['rateValues'])) {
        $item['rateValues'] = round((float) $item['rateValues'], 2);
    }

    if (isset($item['salesTaxApplicable'])) {
        $item['salesTaxApplicable'] = round((float) $item['salesTaxApplicable'], 2);
    }

    // Ensure furtherTax is 0 for registered buyer or 3rd schedule items
    $buyerReg = strtolower(trim($invoiceData['buyerRegistrationType'] ?? ''));
    $saleTypeStr = strtolower(trim($item['saleType'] ?? ''));
    $isThirdSchedule = str_contains($saleTypeStr, '3rd schedule') || str_contains($saleTypeStr, '3rd party') || $saleTypeStr === '23';
    if ($buyerReg === 'registered' || $isThirdSchedule) {
        $item['furtherTax'] = 0;
    }

    if (isset($item['furtherTax'])) {
        $item['furtherTax'] = round((float) $item['furtherTax'], 2);
    }

    if (isset($item['totalValues'])) {
        $item['totalValues'] = round((float) $item['totalValues'], 2);
    }

    // Safeguard: Ensure totalValues reconciles with furtherTax for standard goods
    if (!empty($item['furtherTax']) && (float)$item['furtherTax'] > 0) {
        $expectedTotal = round((float) ($item['valueSalesExcludingST'] ?? 0) + (float) ($item['salesTaxApplicable'] ?? 0) + (float) $item['furtherTax'], 2);
        $totalWithoutFurther = round((float) ($item['valueSalesExcludingST'] ?? 0) + (float) ($item['salesTaxApplicable'] ?? 0), 2);
        $currentTotal = round((float) ($item['totalValues'] ?? 0), 2);
        if (abs($currentTotal - $totalWithoutFurther) < 0.05) {
            $item['totalValues'] = $expectedTotal;
        }
    }

    if (isset($item['discount'])) {
        $item['discount'] = round((float) $item['discount'], 2);
    }

    if (isset($item['fixedNotifiedValueOrRetailPrice'])) {
        $item['fixedNotifiedValueOrRetailPrice'] = round((float) $item['fixedNotifiedValueOrRetailPrice'], 2);
    }

    if (isset($item['ghAmount'])) {
        $item['ghAmount'] = round((float) $item['ghAmount'], 2);
    }

    if (isset($item['ghPercent'])) {
        $item['ghPercent'] = (float) $item['ghPercent'];
    }
}
unset($item);

        // Handle unregistered supplier logic
        $invoiceData = $this->handleUnregisteredSupplier($invoiceData);

        // Remove scenarioId in production
        if (!$user->use_sandbox && isset($invoiceData['scenarioId'])) {
            unset($invoiceData['scenarioId']);
            Log::info('Removed scenarioId for production environment');
        }

        // Ensure top-level null-safe fields
        $invoiceData['invoiceRefNo'] = $invoiceData['invoiceRefNo'] ?? '';

        // Ensure items array exists
        $invoiceData['items'] = $invoiceData['items'] ?? [];
        foreach ($invoiceData['items'] as &$item) {
            // Convert null string fields to empty string
            foreach (['extraTax', 'sroScheduleNo', 'sroItemSerialNo'] as $field) {
                $item[$field] = $item[$field] ?? '';
            }
            // Convert null numeric fields to 0
            foreach (['fixedNotifiedValueOrRetailPrice', 'salesTaxWithheldAtSource', 'furtherTax', 'fedPayable', 'discount'] as $field) {
                $item[$field] = $item[$field] ?? 0;
            }
        }

        // Store buyer information (both Registered and Unregistered)
        if (!empty($invoiceData['buyerNTNCNIC'])) {
            try {
                $buyerSaveData = [
                    'user_id' => $user->id,
                    'business_name' => $invoiceData['buyerBusinessName'] ?? '',
                    'address' => $invoiceData['buyerAddress'] ?? '',
                    'registration_type' => $invoiceData['buyerRegistrationType'] ?? '',
                    'province' => $invoiceData['buyerProvince'] ?? ''
                ];
                if (!empty($buyerMobile)) {
                    $buyerSaveData['mobile_number'] = $buyerMobile;
                }
                Buyer::updateOrCreate(
                    [
                        'ntn_cnic' => $invoiceData['buyerNTNCNIC'],
                        'cid' => $user->c_id
                    ],
                    $buyerSaveData
                );

                Log::info('Buyer information stored/updated', [
                    'user_id' => $user->id,
                    'buyer_ntn_cnic' => $invoiceData['buyerNTNCNIC'],
                    'province' => $invoiceData['buyerProvince'] ?? ''
                ]);
            } catch (\Exception $e) {
                Log::warning('Failed to store buyer information', [
                    'user_id' => $user->id,
                    'error' => $e->getMessage(),
                    'buyer_data' => $invoiceData
                ]);
            }
        }
// Save original items (with rate) for local database
$originalItems = $invoiceData['items'];

// Create a deep copy for FBR API
$fbrItems = json_decode(json_encode($invoiceData['items']), true);

// Remove rate only from FBR items
$cachedTransactionTypes = null;
$cachedUoms = null;

foreach ($fbrItems as &$item) {
    unset($item['rateValues']);
    if (isset($item['rate'])) {
        $rateParsed = json_decode($item['rate'], true);
        if (json_last_error() === JSON_ERROR_NONE && isset($rateParsed['rate_desc'])) {
            $item['rate'] = $rateParsed['rate_desc'];
        }
    }
    // Fallback: If saleType is numeric ID or needs mapping from reference API
    if (isset($item['saleType'])) {
        $st = trim($item['saleType']);
        $isNumeric = is_numeric($st) || ctype_digit((string)$st);
        $isThirdSchedule = strcasecmp($st, 'Third Schedule Goods') === 0 || strcasecmp($st, '3rd Schedule Goods') === 0;

        if ($isNumeric || $isThirdSchedule) {
            try {
                if ($cachedTransactionTypes === null) {
                    $fbrService = $this->getFbrApiService();
                    $ttRes = $fbrService->getTransactionTypeCodes($user->fbr_access_token);
                    $cachedTransactionTypes = ($ttRes['success'] && !empty($ttRes['data'])) ? $ttRes['data'] : [];
                }
                if (!empty($cachedTransactionTypes)) {
                    foreach ($cachedTransactionTypes as $tType) {
                        $id = (string)($tType['transactioN_TYPE_ID'] ?? '');
                        $desc = $tType['transactioN_DESC'] ?? '';
                        if ($isNumeric && $id === (string)$st) {
                            $item['saleType'] = $desc;
                            break;
                        } elseif ($isThirdSchedule && (stripos($desc, '3rd schedule') !== false || stripos($desc, 'third schedule') !== false || $id === '23')) {
                            $item['saleType'] = $desc;
                            break;
                        }
                    }
                }
            } catch (\Exception $e) {
                Log::warning('Failed to map saleType in submitInvoice: ' . $e->getMessage());
            }
        }
    }
    // Fallback: If uoM is numeric ID
    if (isset($item['uoM'])) {
        $uomVal = trim($item['uoM']);
        if (is_numeric($uomVal) || ctype_digit((string)$uomVal)) {
            try {
                if ($cachedUoms === null) {
                    $fbrService = $this->getFbrApiService();
                    $uomRes = $fbrService->getUnitsOfMeasurement($user->fbr_access_token);
                    $cachedUoms = ($uomRes['success'] && !empty($uomRes['data'])) ? $uomRes['data'] : [];
                }
                if (!empty($cachedUoms)) {
                    foreach ($cachedUoms as $u) {
                        $uId = (string)($u['uoM_ID'] ?? $u['id'] ?? '');
                        $uDesc = $u['uoM_DESC'] ?? $u['description'] ?? '';
                        if ($uId === (string)$uomVal && !empty($uDesc)) {
                            $item['uoM'] = $uDesc;
                            break;
                        }
                    }
                }
            } catch (\Exception $e) {
                Log::warning('Failed to map uoM in submitInvoice: ' . $e->getMessage());
            }
        }
    }
}

// Replace only for API submission
$invoiceData['items'] = $fbrItems;

// Submit to FBR API
$result = $this->getFbrApiService()->postInvoiceData($user->fbr_access_token, $invoiceData);

        Log::info('Invoice submission response', [
            'user_id' => $user->id,
            'fbr_response' => $result
        ]);

        if ($result['success'] ?? false) {
            $validationResponse = $result['data']['validationResponse'] ?? null;

            // Check FBR validation status
            if ($validationResponse && ($validationResponse['status'] ?? '') !== 'Valid') {
                $errorDetails = '';
                $statuses = $validationResponse['invoiceStatuses'] ?? [];
                foreach ($statuses as $i => $st) {
                    if (($st['status'] ?? '') !== 'Valid') {
                        $itemNum = $i + 1;
                        $errMsg = $st['error'] ?? 'Unknown error';
                        $errorDetails .= "Item {$itemNum}: {$errMsg}. ";
                    }
                }
                $message = $errorDetails ?: ($validationResponse['error'] ?? 'Validation failed');
                return response()->json([
                    'success' => false,
                    'message' => $message,
                ], $result['status_code'] ?? 400);
            }

            // Prepare draft data for local DB storage
            $draftData = [
                'cid' => $user->c_id,
                'user_id' => $user->id,
                'title' => 'Sale Invoice',
                'notes' => null,
                'seller_ntn_cnic' => $request->input('sellerNTNCNIC'),
                'seller_business_name' => $request->input('sellerBusinessName'),
                'seller_province' => $request->input('sellerProvince'),
                'seller_address' => $request->input('sellerAddress'),
                'invoice_type' => $request->input('invoiceType'),
                'invoice_date' => $request->input('invoiceDate'),
                'invoice_ref_no' => $request->input('invoiceRefNo'),
                'buyer_ntn_cnic' => $request->input('buyerNTNCNIC'),
                'buyer_business_name' => $request->input('buyerBusinessName'),
                'buyer_province' => $request->input('buyerProvince'),
                'buyer_registration_type' => $request->input('buyerRegistrationType'),
                'buyer_address' => $request->input('buyerAddress'),
                'buyer_mobile' => $buyerMobile,
                'items' => json_encode($originalItems),
                'fbr_invoice_no' => $result['data']['invoiceNumber'] ?? null,
                'expense_col'=>$request->input('furtherexpense'),
                'cid'=>auth()->user()->c_id
            ];

            $invoice = SaleInvoiceFbr::create($draftData);

            Log::info('Invoice stored locally', [
                'user_id' => $user->id,
                'invoice_id' => $invoice->id
            ]);

            // If this invoice was submitted from a draft, automatically delete the draft
            if (!empty($draftId)) {
                DraftInvoice::where('id', $draftId)
                    ->where('user_id', $user->id)
                    ->delete();

                Log::info('Draft invoice deleted automatically after FBR submission', [
                    'user_id' => $user->id,
                    'draft_id' => $draftId
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => 'Invoice submitted successfully to FBR',
                'data' => $result
            ]);
        } else {
            Log::warning('Invoice submission failed', [
                'user_id' => $user->id,
                'error' => $result['message'] ?? 'Unknown error',
                'invoice_data' => $invoiceData
            ]);

            return response()->json([
                'success' => false,
                'message' => $result['message'] ?? 'Invoice submission failed',
                'errors' => $result['errors'] ?? null
            ], $result['status_code'] ?? 400);
        }

    } catch (\Exception $e) {
        Log::error('Invoice submission exception', [
            'user_id' => $user->id,
            'error' => $e->getMessage(),
            'trace' => $e->getTraceAsString()
        ]);

        return response()->json([
            'success' => false,
            'message' => 'An error occurred while submitting the invoice: ' . $e->getMessage()
        ], 500);
    }
}

    /**
     * Validate invoice data with FBR
     */
    public function validateInvoice(Request $request)
    {
        $user = Auth::user();

        if (!$user->fbr_access_token) {
            return response()->json([
                'success' => false,
                'message' => 'FBR Access Token is required.'
            ], 400);
        }

        try {
            $invoiceData = $request->all();
            unset($invoiceData['draft_id'], $invoiceData['_token'], $invoiceData['furtherexpense'], $invoiceData['title'], $invoiceData['notes'], $invoiceData['status'], $invoiceData['cid'], $invoiceData['user_id'], $invoiceData['buyerMobile'], $invoiceData['buyer_mobile']);

            // Handle unregistered supplier logic
            $invoiceData = $this->handleUnregisteredSupplier($invoiceData);

            // Remove scenarioId when not using sandbox (production)
            if (!$user->use_sandbox && isset($invoiceData['scenarioId'])) {
                unset($invoiceData['scenarioId']);
                Log::info('Removed scenarioId for production environment during validation');
            }

            Log::info('=== INVOICE VALIDATION REQUEST ===', [
                'user_id' => $user->id,
                'invoice_data_keys' => array_keys($invoiceData),
                'items_count' => count($invoiceData['items'] ?? []),
                'use_sandbox' => $user->use_sandbox
            ]);

            $result = $this->getFbrApiService()->validateInvoiceData(
                $user->fbr_access_token,
                $invoiceData
            );

            return response()->json($result);

        } catch (\Exception $e) {
            Log::error('Invoice validation exception', [
                'user_id' => $user->id,
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Validation failed: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get province codes from FBR API
     */
    public function getProvinceCodes(Request $request)
    {
        $user = Auth::user();

        if (!$user || !$user->fbr_access_token) {
            return response()->json([
                'success' => false,
                'message' => 'FBR Access Token is required. Please set your FBR Access Token in your profile to load provinces.'
            ], 400);
        }

        $result = $this->getFbrApiService()->getProvinceCodes($user->fbr_access_token);
        return response()->json($result);
    }

    /**
     * Get HS codes with UOM from FBR API
     */
    public function getHsCodes()
    {
        $user = Auth::user();

        if (!$user->fbr_access_token) {
            return response()->json([
                'success' => false,
                'message' => 'FBR Access Token is required.'
            ], 400);
        }

        try {
            $result = $this->getFbrApiService()->getItemDescriptionCodes($user->fbr_access_token);
            return response()->json($result);
        } catch (\Exception $e) {
            Log::error('Error fetching HS codes', [
                'user_id' => $user->id,
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch HS codes: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get item description codes from FBR API
     */
    public function getItemDescriptionCodes()
    {
        $user = Auth::user();

        if (!$user->fbr_access_token) {
            return response()->json([
                'success' => false,
                'message' => 'FBR Access Token is required.'
            ], 400);
        }

        try {
            $result = $this->getFbrApiService()->getItemDescriptionCodes($user->fbr_access_token);
            return response()->json($result);
        } catch (\Exception $e) {
            Log::error('Error fetching item description codes', [
                'user_id' => $user->id,
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch item description codes: ' . $e->getMessage()
            ], 500);
        }
    }

        /**
     * Search item description codes from FBR API with pagination and filtering
     */
    public function searchItemDescriptionCodes(Request $request)
    {
        $user = Auth::user();

        if (!$user || !$user->fbr_access_token) {
            return response()->json([
                'success' => false,
                'message' => 'FBR Access Token is required.'
            ], 400);
        }

        $fbrAccessToken = $user->fbr_access_token;

        $search = $request->query('search', '');
        $limit = min((int) $request->query('limit', 20), 50); // Max 50 items per page
        $page = (int) $request->query('page', 1);

        try {
            // Cache key for HS codes - cache for 24 hours since HS codes don't change frequently
            $cacheKey = 'fbr_hs_codes_' . md5($fbrAccessToken);

            // Get all item description codes from cache or FBR API
            $allItems = Cache::remember($cacheKey, 86400, function () use ($fbrAccessToken) {
                $result = $this->getFbrApiService()->getItemDescriptionCodes($fbrAccessToken);

                if (!$result['success'] || !isset($result['data'])) {
                    throw new \Exception('Failed to fetch item description codes from FBR API');
                }

                Log::info('HS codes fetched from FBR API and cached', [
                    'count' => count($result['data'])
                ]);

                return $result['data'];
            });

            // Filter by search term if provided
            if (!empty($search)) {
                $allItems = array_filter($allItems, function($item) use ($search) {
                    $code = $item['hS_CODE'] ?? $item['code'] ?? '';
                    $description = $item['description'] ?? $item['itemDescription'] ?? '';

                    return stripos($code, $search) !== false ||
                           stripos($description, $search) !== false;
                });
            }

            // Reset array keys after filtering
            $allItems = array_values($allItems);

            // Calculate pagination
            $total = count($allItems);
            $offset = ($page - 1) * $limit;
            $hasMore = $offset + $limit < $total;

            // Get items for current page
            $items = array_slice($allItems, $offset, $limit);

            return response()->json([
                'success' => true,
                'data' => $items,
                'has_more' => $hasMore,
                'total' => $total,
                'page' => $page,
                'limit' => $limit,
                'cached' => Cache::has($cacheKey) // Indicate if data was served from cache
            ]);

        } catch (\Exception $e) {
            Log::error('Error searching item description codes', [
                'search' => $search,
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to search item description codes: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get units of measurement from FBR API
     */
    public function getUnitsOfMeasurement(Request $request)
    {
        $user = Auth::user();

        if (!$user || !$user->fbr_access_token) {
            return response()->json([
                'success' => false,
                'message' => 'FBR Access Token is required.'
            ], 400);
        }

        $result = $this->getFbrApiService()->getUnitsOfMeasurement($user->fbr_access_token);
        return response()->json($result);
    }

    /**
     * Get UOM based on HS code from FBR API
     */
    public function getUomByHsCode(Request $request)
    {
        $user = Auth::user();

        if (!$user->fbr_access_token) {
            return response()->json([
                'success' => false,
                'message' => 'FBR Access Token is required.'
            ], 400);
        }

        $validator = Validator::make($request->all(), [
            'hs_code' => 'required|string'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'HS Code is required.',
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            $result = $this->getFbrApiService()->getHsCodesWithUom($user->fbr_access_token, $request->hs_code);

            Log::info('=== UOM BY HS CODE REQUEST ===', [
                'user_id' => $user->id,
                'hs_code' => $request->hs_code,
                'api_result_success' => $result['success'],
                'api_result_count' => $result['success'] ? count($result['data'] ?? []) : 0,
                'annexure_id_used' => 3,
                'result' => $result,
                'data_structure' => $result['success'] ? array_keys($result['data'][0] ?? []) : []
            ]);

            if ($result['success'] && $result['data']) {
                // Since we're passing a specific HS code, the API should return UOM data for that code
                $hsCode = $request->hs_code;
                $uomData = [];

                // Process the API response - it should contain UOM data for the specific HS code
                if (is_array($result['data'])) {
                    foreach ($result['data'] as $item) {
                        $uomId = $item['uoM_ID'] ?? $item['uom_id'] ?? $item['id'] ?? $item['uoM_Code'] ?? null;
                        $uomDesc = $item['description'] ?? $item['uoM_DESC'] ?? $item['desc'] ?? $item['itemDescription'] ?? $item['uom_desc'] ?? null;

                        if ($uomId !== null && $uomDesc !== null) {
                            $uomData[] = [
                                'uoM_ID' => $uomId,
                                'description' => $uomDesc
                            ];
                        }

                        // Handle nested UOM structure if exists
                        if (isset($item['uoms']) && is_array($item['uoms'])) {
                            foreach ($item['uoms'] as $uom) {
                                $subId = $uom['uoM_ID'] ?? $uom['id'] ?? $uom['uom_id'] ?? null;
                                $subDesc = $uom['description'] ?? $uom['uoM_DESC'] ?? $uom['desc'] ?? null;
                                if ($subId !== null && $subDesc !== null) {
                                    $uomData[] = [
                                        'uoM_ID' => $subId,
                                        'description' => $subDesc
                                    ];
                                }
                            }
                        }
                    }
                }

                // Remove duplicates based on UOM ID
                $uniqueUomData = [];
                $seenIds = [];
                foreach ($uomData as $uom) {
                    if (!in_array($uom['uoM_ID'], $seenIds)) {
                        $uniqueUomData[] = $uom;
                        $seenIds[] = $uom['uoM_ID'];
                    }
                }

                if (!empty($uniqueUomData)) {
                    Log::info('UOM data found for HS code', [
                        'hs_code' => $hsCode,
                        'uom_count' => count($uniqueUomData),
                        'uom_data' => $uniqueUomData
                    ]);

                    return response()->json([
                        'success' => true,
                        'data' => $uniqueUomData,
                        'hs_code' => $hsCode,
                        'message' => 'UOM data found for HS Code: ' . $hsCode
                    ]);
                } else {
                    // If no UOM data found, fall back to general UOM
                    Log::info('No UOM data found for specific HS code, falling back to general UOM', [
                        'hs_code' => $hsCode,
                        'api_response' => $result,
                        'processed_data' => $result['data'] ?? [],
                        'uom_data_extracted' => $uomData
                    ]);

                    $generalUomResult = $this->getFbrApiService()->getUnitsOfMeasurement($user->fbr_access_token);
                    return response()->json([
                        'success' => true,
                        'data' => $generalUomResult['data'] ?? [],
                        'hs_code' => $hsCode,
                        'fallback' => true,
                        'message' => 'No specific UOM found for this HS code, showing general UOM options'
                    ]);
                }
            } else {
                return response()->json([
                    'success' => false,
                    'message' => $result['message'] ?? 'Failed to fetch UOM for HS code.'
                ], 500);
            }

        } catch (\Exception $e) {
            Log::error('Error fetching UOM for HS code', [
                'user_id' => $user->id,
                'hs_code' => $request->hs_code,
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch UOM for HS code: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get transaction type codes from FBR API
     */
    public function getTransactionTypeCodes(Request $request)
    {
        $user = Auth::user();

        if (!$user || !$user->fbr_access_token) {
            return response()->json([
                'success' => false,
                'message' => 'FBR Access Token is required.'
            ], 400);
        }

        $result = $this->getFbrApiService()->getTransactionTypeCodes($user->fbr_access_token);
        return response()->json($result);
    }

    /**
     * Get tax rates from FBR API
     */
    public function getTaxRates()
    {
        $user = Auth::user();

        if (!$user->fbr_access_token) {
            return response()->json([
                'success' => false,
                'message' => 'FBR Access Token is required.'
            ], 400);
        }

        try {
            $result = $this->getFbrApiService()->getTaxRates($user->fbr_access_token);
            return response()->json($result);
        } catch (\Exception $e) {
            Log::error('Error fetching tax rates', [
                'user_id' => $user->id,
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch tax rates: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get document type codes from FBR API
     */
    public function getDocumentTypeCodes()
    {
        $user = Auth::user();

        if (!$user->fbr_access_token) {
            return response()->json([
                'success' => false,
                'message' => 'FBR Access Token is required.'
            ], 400);
        }

        try {
            $result = $this->getFbrApiService()->getDocumentTypeIds($user->fbr_access_token);
            return response()->json($result);
        } catch (\Exception $e) {
            Log::error('Error fetching document type codes', [
                'user_id' => $user->id,
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch document type codes: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get registration type for a given NTN/CNIC
     */
    public function getRegistrationType(Request $request)
    {
        $user = Auth::user();

        if (!$user->fbr_access_token) {
            return response()->json([
                'success' => false,
                'message' => 'FBR Access Token is required.'
            ], 400);
        }

        $validator = Validator::make($request->all(), [
            'registration_no' => 'required|string|max:20'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid registration number.',
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            $result = $this->getFbrApiService()->getRegistrationType(
                $user->fbr_access_token,
                $request->registration_no
            );

            // Handle FBR specific response format
            if ($result['success'] && isset($result['data'])) {
                $data = $result['data'];

                // Check if the response has the expected structure
                if (isset($data['statuscode'])) {
                    if ($data['statuscode'] === '00' || $data['statuscode'] === '01') {
                        return response()->json([
                            'success' => true,
                            'data' => [
                                'registration_no' => $data['REGISTRATION_NO'] ?? $request->registration_no,
                                'registration_type' => $data['REGISTRATION_TYPE'] ?? 'unregistered'
                            ]
                        ]);
                    } else {
                        return response()->json([
                            'success' => false,
                            'message' => 'Invalid registration number or API error.'
                        ], 400);
                    }
                } else {
                    return response()->json([
                        'success' => false,
                        'message' => 'Unexpected response format from FBR API.'
                    ], 500);
                }
            } else {
                return response()->json([
                    'success' => false,
                    'message' => $result['message'] ?? 'Failed to fetch registration type.'
                ], 500);
            }

        } catch (\Exception $e) {
            Log::error('Error fetching registration type', [
                'user_id' => $user->id,
                'registration_no' => $request->registration_no,
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch registration type: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get sale type to rate based on date, transaction type, and province
     */
    public function getSaleTypeToRate(Request $request)
    {
        $user = Auth::user();

        if (!$user->fbr_access_token) {
            return response()->json([
                'success' => false,
                'message' => 'FBR Access Token is required.'
            ], 400);
        }

        $validator = Validator::make($request->all(), [
            'date' => 'required|date',
            'trans_type_id' => 'required|integer',
            'origination_supplier' => 'required|integer'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid request parameters.',
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            // Format date to DD-MmmYYYY format as expected by FBR API (e.g., 24-Feb2024)
            $date = \Carbon\Carbon::parse($request->date)->format('d-MY');

            $result = $this->getFbrApiService()->getSaleTypeToRate(
                $user->fbr_access_token,
                $date,
                $request->trans_type_id,
                $request->origination_supplier
            );

            // If originationSupplier = 7 returned empty, try with 1 (Punjab alternate code in FBR)
            if ((!$result['success'] || empty($result['data'])) && in_array((int)$request->origination_supplier, [1, 7])) {
                $altSupplier = ((int)$request->origination_supplier === 7) ? 1 : 7;
                $altResult = $this->getFbrApiService()->getSaleTypeToRate(
                    $user->fbr_access_token,
                    $date,
                    $request->trans_type_id,
                    $altSupplier
                );
                if ($altResult['success'] && !empty($altResult['data'])) {
                    $result = $altResult;
                }
            }

            // Fallback for standard rate (transTypeId = 75) if FBR is down or returns empty
            if ((!$result['success'] || empty($result['data'])) && (int)$request->trans_type_id === 75) {
                return response()->json([
                    'success' => true,
                    'data' => [
                        [
                            'ratE_ID' => 728,
                            'ratE_DESC' => '18%',
                            'ratE_VALUE' => 18
                        ]
                    ]
                ]);
            }

            if ($result['success']) {
                $rates = $result['data'] ?? [];
                if (empty($rates)) {
                    // Safe defaults for transaction types that have 0% rate in FBR (e.g. Zero rate, Exempt, DTRE)
                    if (in_array((int)$request->trans_type_id, [78, 80, 81, 82, 83, 86, 88, 89, 91, 92, 95, 138])) {
                        $rates = [
                            [
                                'ratE_ID' => 727,
                                'ratE_DESC' => '0%',
                                'ratE_VALUE' => 0
                            ]
                        ];
                    }
                }
                return response()->json([
                    'success' => true,
                    'data' => $rates
                ]);
            } else {
                return response()->json([
                    'success' => false,
                    'message' => $result['message'] ?? 'Failed to fetch rate information.'
                ], 500);
            }

        } catch (\Exception $e) {
            Log::error('Error fetching sale type to rate', [
                'user_id' => $user->id,
                'date' => $request->date,
                'trans_type_id' => $request->trans_type_id,
                'origination_supplier' => $request->origination_supplier,
                'error' => $e->getMessage()
            ]);

            // Fallback for standard rate on unexpected exception
            if ((int)$request->trans_type_id === 75) {
                return response()->json([
                    'success' => true,
                    'data' => [
                        [
                            'ratE_ID' => 728,
                            'ratE_DESC' => '18%',
                            'ratE_VALUE' => 18
                        ]
                    ]
                ]);
            }

            // Fallback for zero rate on unexpected exception
            if (in_array((int)$request->trans_type_id, [78, 80])) {
                return response()->json([
                    'success' => true,
                    'data' => [
                        [
                            'ratE_ID' => 727,
                            'ratE_DESC' => '0%',
                            'ratE_VALUE' => 0
                        ]
                    ]
                ]);
            }

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch rate information: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get SRO schedule based on rate ID, date, and origination supplier
     */
    public function getSroSchedule(Request $request)
    {
        $user = Auth::user();

        if (!$user->fbr_access_token) {
            return response()->json([
                'success' => false,
                'message' => 'FBR Access Token is required.'
            ], 400);
        }

        $validator = Validator::make($request->all(), [
            'rate_id' => 'required|integer',
            'date' => 'required|date',
            'origination_supplier_csv' => 'required|integer'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid request parameters.',
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            // Format date to DD-MmmYYYY format as expected by FBR API (e.g., 04-Feb2024)
            $date = \Carbon\Carbon::parse($request->date)->format('d-MY');

            $result = $this->getFbrApiService()->getSroSchedule(
                $user->fbr_access_token,
                $request->rate_id,
                $date,
                $request->origination_supplier_csv
            );

            if ($result['success']) {
                return response()->json([
                    'success' => true,
                    'data' => $result['data']
                ]);
            } else {
                return response()->json([
                    'success' => false,
                    'message' => $result['message'] ?? 'Failed to fetch SRO schedule information.'
                ], 500);
            }

        } catch (\Exception $e) {
            Log::error('Error fetching SRO schedule', [
                'user_id' => $user->id,
                'rate_id' => $request->rate_id,
                'date' => $request->date,
                'origination_supplier_csv' => $request->origination_supplier_csv,
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch SRO schedule information: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get SRO items based on date and SRO ID
     */
    public function getSroItem(Request $request)
    {
        $user = Auth::user();

        if (!$user->fbr_access_token) {
            return response()->json([
                'success' => false,
                'message' => 'FBR Access Token is required.'
            ], 400);
        }

        $validator = Validator::make($request->all(), [
            'date' => 'required|date',
            'sro_id' => 'required|integer'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid request parameters.',
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            // Format date to YYYY-MM-DD format as expected by FBR API (e.g., 2025-03-25)
            $date = \Carbon\Carbon::parse($request->date)->format('Y-m-d');

            $result = $this->getFbrApiService()->getSroItem(
                $user->fbr_access_token,
                $date,
                $request->sro_id
            );

            if ($result['success']) {
                return response()->json([
                    'success' => true,
                    'data' => $result['data']
                ]);
            } else {
                return response()->json([
                    'success' => false,
                    'message' => $result['message'] ?? 'Failed to fetch SRO item information.'
                ], 500);
            }

        } catch (\Exception $e) {
            Log::error('Error fetching SRO item', [
                'user_id' => $user->id,
                'date' => $request->date,
                'sro_id' => $request->sro_id,
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch SRO item information: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Prepare invoice data according to FBR API specifications
     */
    private function prepareInvoiceData(array $requestData, array $referenceData): array
    {
        // Helper function to find province description by code
        $getProvinceDesc = function($code) use ($referenceData) {
            $provincesData = $referenceData['provinces'] ?? [];

            Log::info('=== PROVINCE MAPPING DEBUG ===', [
                'searching_for_code' => $code,
                'code_type' => gettype($code),
                'provinces_count' => count($provincesData),
                'provinces_sample' => array_slice($provincesData, 0, 3)
            ]);

            foreach ($provincesData as $province) {
                $provinceCode = $province['stateProvinceCode'] ?? '';
                $provinceDesc = $province['stateProvinceDesc'] ?? '';

                // Try both string and numeric comparison
                if ($provinceCode == $code || $provinceCode === (string)$code || $provinceCode === (int)$code) {
                    Log::info('Province mapping found', [
                        'code' => $code,
                        'matched_province_code' => $provinceCode,
                        'description' => $provinceDesc
                    ]);
                    return $provinceDesc ?: $code;
                }
            }

            Log::warning('Province mapping not found', [
                'code' => $code,
                'returning_original' => $code
            ]);
            return $code; // Return original if not found
        };

        // Helper function to find UoM description by ID
        $getUoMDesc = function($id) use ($referenceData) {
            $uoMsData = $referenceData['uoMs'] ?? [];

            Log::info('=== UOM MAPPING DEBUG ===', [
                'searching_for_id' => $id,
                'id_type' => gettype($id),
                'uoms_count' => count($uoMsData),
                'uoms_sample' => array_slice($uoMsData, 0, 3)
            ]);

            foreach ($uoMsData as $uom) {
                $uomId = $uom['uoM_ID'] ?? $uom['id'] ?? '';
                $uomDesc = $uom['uoM_DESC'] ?? $uom['description'] ?? '';

                // Try both string and numeric comparison
                if ($uomId == $id || $uomId === (string)$id || $uomId === (int)$id) {
                    Log::info('UoM mapping found', [
                        'id' => $id,
                        'matched_uom_id' => $uomId,
                        'description' => $uomDesc
                    ]);
                    return $uomDesc ?: $id;
                }
            }

            Log::warning('UoM mapping not found', [
                'id' => $id,
                'returning_original' => $id
            ]);
            return $id; // Return original if not found
        };

        // Helper function to find transaction type description by ID
        $getTransactionTypeDesc = function($id) use ($referenceData) {
            $transactionTypesData = $referenceData['transactionTypes'] ?? [];

            Log::info('=== TRANSACTION TYPE MAPPING DEBUG ===', [
                'searching_for_id' => $id,
                'id_type' => gettype($id),
                'transaction_types_count' => count($transactionTypesData),
                'transaction_types_sample' => array_slice($transactionTypesData, 0, 3)
            ]);

            foreach ($transactionTypesData as $type) {
                $typeId = $type['transactioN_TYPE_ID'] ?? '';
                $typeDesc = $type['transactioN_DESC'] ?? '';

                // Try both string and numeric comparison
                if ($typeId == $id || $typeId === (string)$id || $typeId === (int)$id) {
                    Log::info('Transaction type mapping found', [
                        'id' => $id,
                        'matched_type_id' => $typeId,
                        'description' => $typeDesc
                    ]);
                    return $typeDesc ?: $id;
                }
            }

            Log::warning('Transaction type mapping not found', [
                'id' => $id,
                'returning_original' => $id
            ]);
            return $id; // Return original if not found
        };

                // Prepare items array
        $items = [];
        foreach ($requestData['items'] as $item) {
            // Rate comes directly from FBR API response (rate_desc) and is already in correct format
            $rate = $item['rate'] ?? '';

            // Convert UoM ID to description
            $uoMLabel = $getUoMDesc($item['uoM'] ?? '');

            // Convert sale type ID to description
            $saleTypeLabel = $getTransactionTypeDesc($item['saleType'] ?? '');

            $items[] = [
                'hsCode' => $item['hsCode'],
                'productDescription' => $item['productDescription'],
                'rate' => $rate, // Rate from FBR API (e.g., "Rs 5" or "Exempt")
                'uom' => $uoMLabel, // Use description instead of ID
                'quantity' => (int) $item['quantity'],
                'totalValues' => (int) $item['totalValues'],
                'valueSalesExcludingST' => (int) $item['valueSalesExcludingST'],
                'fixedNotifiedValueOrRetailPrice' => (int) ($item['fixedNotifiedValueOrRetailPrice'] ?? 0),
                'salesTaxApplicable' => (int) $item['salesTaxApplicable'],
                'salesTaxWithheldAtSource' => (int) ($item['salesTaxWithheldAtSource'] ?? 0),
                'extraTax' => $item['extraTax'] ?? '',
                'furtherTax' => (int) ($item['furtherTax'] ?? 0),
                'sroScheduleNo' => $item['sroScheduleNo'] ?? '',
                'fedPayable' => (int) ($item['fedPayable'] ?? 0),
                'discount' => (int) ($item['discount'] ?? 0),
                'saleType' => $saleTypeLabel, // Use description instead of ID
                'sroItemSerialNo' => $item['sroItemSerialNo'] ?? ''
            ];
        }

        // Convert province codes to descriptions
        $sellerProvinceLabel = $getProvinceDesc($requestData['sellerProvince'] ?? '');
        $buyerProvinceLabel = $getProvinceDesc($requestData['buyerProvince'] ?? '');

        // Create flat structure to match expected payload
        $invoiceData = [
            'invoiceType' => $requestData['invoiceType'],
            'invoiceDate' => $requestData['invoiceDate'],
            'sellerNTNCNIC' => $requestData['sellerNTNCNIC'],
            'sellerBusinessName' => $requestData['sellerBusinessName'],
            'sellerProvince' => $sellerProvinceLabel, // Use description instead of code
            'sellerAddress' => $requestData['sellerAddress'],
            'buyerNTNCNIC' => $requestData['buyerNTNCNIC'],
            'buyerBusinessName' => $requestData['buyerBusinessName'],
            'buyerProvince' => $buyerProvinceLabel, // Use description instead of code
            'buyerAddress' => $requestData['buyerAddress'],
            'buyerRegistrationType' => $requestData['buyerRegistrationType'],
            'invoiceRefNo' => $requestData['invoiceRefNo'] ?? '',
            'items' => $items
        ];

        // Only include scenarioId if present in request data (sandbox mode)
        if (isset($requestData['scenarioId'])) {
            $invoiceData['scenarioId'] = $requestData['scenarioId'];
        }

        // Log the payload for debugging with ID to label mappings
        Log::info('Prepared Invoice Data Payload with Label Mappings', [
            'payload' => $invoiceData,
            'date_format' => $requestData['invoiceDate'],
            'items_count' => count($items),
            'label_mappings' => [
                'seller_province' => $requestData['sellerProvince'] . ' -> ' . $sellerProvinceLabel,
                'buyer_province' => $requestData['buyerProvince'] . ' -> ' . $buyerProvinceLabel,
                'sample_uom_mapping' => isset($items[0]) ? ($requestData['items'][0]['uoM'] ?? '') . ' -> ' . ($items[0]['uom'] ?? '') : 'No items',
                'sample_saletype_mapping' => isset($items[0]) ? ($requestData['items'][0]['saleType'] ?? '') . ' -> ' . ($items[0]['saleType'] ?? '') : 'No items'
            ]
        ]);

        return $invoiceData;
    }

    /**
     * Load reference data for mapping
     */
    private function loadReferenceData($accessToken)
    {
        $provinces = [];
        $hsCodes = [];
        $uoMs = [];
        $transactionTypes = [];

        try {
            $fbrService = $this->getFbrApiService();

            // Load provinces
            $provincesResult = $fbrService->getProvinceCodes($accessToken);
            if ($provincesResult['success']) {
                $provinces = $provincesResult['data'] ?? [];
            }

            // Load HS codes (Item Description Codes)
            $hsCodesResult = $fbrService->getItemDescriptionCodes($accessToken);
            if ($hsCodesResult['success']) {
                $hsCodes = $hsCodesResult['data'] ?? [];
            }

            // Load Units of Measurement
            $uoMsResult = $fbrService->getUnitsOfMeasurement($accessToken);
            if ($uoMsResult['success']) {
                $uoMs = $uoMsResult['data'] ?? [];
            }

            // Load Transaction Types
            $transactionTypesResult = $fbrService->getTransactionTypeCodes($accessToken);
            if ($transactionTypesResult['success']) {
                $transactionTypes = $transactionTypesResult['data'] ?? [];
            }

            // Debug log the loaded reference data
            Log::info('=== REFERENCE DATA LOADED ===', [
                'provinces_count' => count($provinces),
                'provinces_sample' => array_slice($provinces, 0, 2),
                'uoms_count' => count($uoMs),
                'uoms_sample' => array_slice($uoMs, 0, 2),
                'transaction_types_count' => count($transactionTypes),
                'transaction_types_sample' => array_slice($transactionTypes, 0, 2)
            ]);

        } catch (\Exception $e) {
            Log::error('Error loading reference data', [
                'error' => $e->getMessage()
            ]);
        }

        return [
            'provinces' => $provinces,
            'hsCodes' => $hsCodes,
            'uoMs' => $uoMs,
            'transactionTypes' => $transactionTypes
        ];
    }

    /**
     * Handle unregistered supplier logic
     * When buyerRegistrationType is "Unregistered", set specific values for buyer fields
     */
    private function handleUnregisteredSupplier(array $invoiceData): array
    {
        if (isset($invoiceData['buyerRegistrationType']) &&
            $invoiceData['buyerRegistrationType'] === 'Unregistered') {

            // Keep original buyerNTNCNIC — FBR still requires a valid 7-digit NTN or 13-digit CNIC
            // Set fallback for business name and address if empty
            if (empty($invoiceData['buyerBusinessName'])) {
                $invoiceData['buyerBusinessName'] = 'Unregistered Supplies';
            }
            if (empty($invoiceData['buyerAddress'])) {
                $invoiceData['buyerAddress'] = '';
            }

            Log::info('Applied unregistered supplier logic', [
                'kept_ntn_cnic' => $invoiceData['buyerNTNCNIC'] ?? 'not set',
                'business_name' => $invoiceData['buyerBusinessName'] ?? 'not set',
                'address' => $invoiceData['buyerAddress'] ?? 'not set'
            ]);
        }

        return $invoiceData;
    }

    /**
     * Get buyers for autocomplete
     */
    public function getBuyers(Request $request)
    {
        $user = Auth::user();
        $search = $request->query('search', '');
        $limit = max(1, min((int) $request->query('limit', 10), 100));

        try {
$query = \App\Models\Buyer::query();
            if (!empty($search)) {
                $query->search($search);
            }

            $buyers = $query->orderBy('updated_at', 'desc')
                          ->limit($limit)
                          ->where('cid',auth()->user()->c_id)
                          ->get(['id', 'ntn_cnic', 'business_name', 'address', 'registration_type', 'province', 'mobile_number']);

            return response()->json([
                'success' => true,
                'data' => $buyers,
                'total' => $buyers->count()
            ]);

        } catch (\Exception $e) {
            Log::error('Error fetching buyers', [
                'user_id' => $user->id,
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch buyers: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Search buyers by NTN/CNIC for autocomplete
     */
    public function searchBuyersByNtn(Request $request)
    {
        $user = Auth::user();
        $ntnSearch = $request->query('ntn', '');
        $limit = max(1, min((int) $request->query('limit', 10), 100));

        if (strlen($ntnSearch) < 2) {
            return response()->json([
                'success' => true,
                'data' => [],
                'message' => 'Please enter at least 2 characters'
            ]);
        }

        try {
            $buyers = Buyer::searchByNtnCnic($ntnSearch)
                          ->orderBy('updated_at', 'desc')
                          ->limit($limit)
                          ->where('cid',auth()->user()->c_id)
                          ->get(['id', 'ntn_cnic', 'business_name', 'address', 'registration_type', 'province', 'mobile_number']);

            return response()->json([
                'success' => true,
                'data' => $buyers,
                'total' => $buyers->count()
            ]);

        } catch (\Exception $e) {
            Log::error('Error searching buyers by NTN', [
                'user_id' => $user->id,
                'ntn_search' => $ntnSearch,
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to search buyers: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get buyer details by ID
     */
    public function getBuyerById(Request $request, $id)
    {
        $user = Auth::user();

        try {
            $buyer = Buyer::where('cid', $user->c_id)->findOrFail($id);

            return response()->json([
                'success' => true,
                'data' => $buyer
            ]);

        } catch (\Exception $e) {
            Log::error('Error fetching buyer by ID', [
                'user_id' => $user->id,
                'buyer_id' => $id,
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Buyer not found'
            ], 404);
        }
    }

    /**
     * Update buyer details
     */
    public function updateBuyer(Request $request, $id)
    {
        $user = Auth::user();

        $validated = $request->validate([
            'ntn_cnic' => 'required|string|max:50',
            'business_name' => 'required|string|max:255',
            'province' => 'nullable|string|max:100',
            'registration_type' => 'nullable|string|max:50',
            'address' => 'nullable|string|max:500',
            'mobile_number' => 'nullable|string|max:50',
        ]);

        try {
            $buyer = Buyer::where('cid', $user->c_id)->findOrFail($id);
            $buyer->update($validated);

            return response()->json([
                'success' => true,
                'message' => 'Buyer updated successfully',
                'data' => $buyer
            ]);
        } catch (\Exception $e) {
            Log::error('Error updating buyer', [
                'user_id' => $user->id,
                'buyer_id' => $id,
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to update buyer: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Delete buyer
     */
    public function deleteBuyer(Request $request, $id)
    {
        $user = Auth::user();

        try {
            $buyer = Buyer::where('cid', $user->c_id)->findOrFail($id);
            $buyer->delete();

            return response()->json([
                'success' => true,
                'message' => 'Buyer deleted successfully'
            ]);
        } catch (\Exception $e) {
            Log::error('Error deleting buyer', [
                'user_id' => $user->id,
                'buyer_id' => $id,
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to delete buyer: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Display edit form for an existing FBR Sale Invoice within 72 hours
     */
    public function editSaleInvoice($id)
    {
        $user = Auth::user();

        if (!$user->fbr_access_token) {
            return redirect()->route('profile.edit')
                ->with('warning', 'Please set your FBR Access Token in your profile to use the invoicing system.');
        }

        // Find invoice for this company
        $invoice = SaleInvoiceFbr::where('cid', $user->c_id)->findOrFail($id);

        // Check 72-hour window
        $createdAt = $invoice->created_at ? \Carbon\Carbon::parse($invoice->created_at) : \Carbon\Carbon::parse($invoice->invoice_date);
        $hoursPassed = $createdAt->diffInHours(now());
        if ($hoursPassed > 72) {
            return redirect()->route('premiertax.sales.index')
                ->with('error', 'This invoice cannot be edited because the 72-hour FBR correction window has expired (' . round($hoursPassed, 1) . ' hours passed).');
        }

        // Load reference data from FBR API / cache
        $provinces = [];
        $hsCodes = [];
        $uoMs = [];
        $transactionTypes = [];

        try {
            $fbrService = $this->getFbrApiService();

            $provincesResult = $fbrService->getProvinceCodes($user->fbr_access_token);
            if ($provincesResult['success']) {
                $provinces = $provincesResult['data'] ?? [];
            }

            $hsCodesResult = $fbrService->getItemDescriptionCodes($user->fbr_access_token);
            if ($hsCodesResult['success']) {
                $hsCodes = $hsCodesResult['data'] ?? [];
            }

            $uoMsResult = $fbrService->getUnitsOfMeasurement($user->fbr_access_token);
            if ($uoMsResult['success']) {
                $uoMs = $uoMsResult['data'] ?? [];
            }

            $transactionTypesResult = $fbrService->getTransactionTypeCodes($user->fbr_access_token);
            if ($transactionTypesResult['success']) {
                $transactionTypes = $transactionTypesResult['data'] ?? [];
            }
        } catch (\Exception $e) {
            Log::error('Error loading FBR reference data for edit', [
                'user_id' => $user->id,
                'error' => $e->getMessage()
            ]);
        }

        $existingProducts = [];
        try {
            $registeredProducts = \App\Models\ProductMaster::where('c_id', $user->c_id)->pluck('prod_name')->filter()->toArray();
            $previousInvoices = \App\Models\SaleInvoiceFbr::where('cid', $user->c_id)->pluck('items');
            $savedDescriptions = [];
            foreach ($previousInvoices as $itemsJson) {
                $itemsArr = is_string($itemsJson) ? json_decode($itemsJson, true) : ($itemsJson ?? []);
                if (is_array($itemsArr)) {
                    foreach ($itemsArr as $item) {
                        if (!empty($item['productDescription'])) {
                            $savedDescriptions[] = trim($item['productDescription']);
                        }
                    }
                }
            }
            $existingProducts = array_values(array_unique(array_filter(array_merge($registeredProducts, $savedDescriptions))));
        } catch (\Exception $e) {
            Log::error('Error fetching existing products', ['error' => $e->getMessage()]);
        }

        $items = $invoice->items;
        if (is_string($items)) {
            $items = json_decode($items, true) ?: [];
        }

        $hoursRemaining = max(0, 72 - $hoursPassed);

        return view('SaleInvoice.edit', compact('invoice', 'items', 'provinces', 'hsCodes', 'uoMs', 'transactionTypes', 'user', 'existingProducts', 'hoursRemaining'));
    }

    /**
     * Resubmit an edited FBR Sale Invoice within 72 hours (Method 2: Auto Credit Note + New Invoice)
     */
    public function resubmitSaleInvoice(Request $request, $id)
    {
        $user = Auth::user();

        if (!$user->fbr_access_token) {
            return response()->json([
                'success' => false,
                'message' => 'FBR Access Token is required. Please update your profile.'
            ], 400);
        }

        // Find invoice for this company
        $invoice = SaleInvoiceFbr::where('cid', $user->c_id)->findOrFail($id);

        // Check 72-hour window
        $createdAt = $invoice->created_at ? \Carbon\Carbon::parse($invoice->created_at) : \Carbon\Carbon::parse($invoice->invoice_date);
        $hoursPassed = $createdAt->diffInHours(now());
        if ($hoursPassed > 72) {
            return response()->json([
                'success' => false,
                'message' => '72 hours have passed since this invoice was issued. Under FBR rules, this invoice is locked and cannot be edited.'
            ], 422);
        }

        try {
            $originalFbrNo = $invoice->fbr_invoice_no;

            // =========================================================================
            // STEP 1: AUTOMATIC CREDIT NOTE SUBMISSION TO FBR (Reverse Old Invoice)
            // =========================================================================
            $originalItems = $invoice->items;
            if (is_string($originalItems)) {
                $originalItems = json_decode($originalItems, true) ?: [];
            }

            // Build Credit Note items from original invoice
            $cnItems = [];
            foreach ($originalItems as $it) {
                $cnItem = (array) $it;
                $cnItem['quantity'] = isset($cnItem['quantity']) ? (float)$cnItem['quantity'] : 0;
                $cnItem['rateValues'] = isset($cnItem['rateValues']) ? (float)$cnItem['rateValues'] : 0;
                $cnItem['valueSalesExcludingST'] = isset($cnItem['valueSalesExcludingST']) ? (float)$cnItem['valueSalesExcludingST'] : 0;
                $cnItem['salesTaxApplicable'] = isset($cnItem['salesTaxApplicable']) ? (float)$cnItem['salesTaxApplicable'] : 0;
                $cnItem['furtherTax'] = isset($cnItem['furtherTax']) ? (float)$cnItem['furtherTax'] : 0;
                $cnItem['totalValues'] = isset($cnItem['totalValues']) ? (float)$cnItem['totalValues'] : 0;
                $cnItem['extraTax'] = $cnItem['extraTax'] ?? '';
                $cnItem['sroScheduleNo'] = $cnItem['sroScheduleNo'] ?? '';
                $cnItem['sroItemSerialNo'] = $cnItem['sroItemSerialNo'] ?? '';
                $cnItem['fixedNotifiedValueOrRetailPrice'] = $cnItem['fixedNotifiedValueOrRetailPrice'] ?? 0;
                $cnItem['salesTaxWithheldAtSource'] = $cnItem['salesTaxWithheldAtSource'] ?? 0;
                $cnItem['fedPayable'] = $cnItem['fedPayable'] ?? 0;
                $cnItem['discount'] = $cnItem['discount'] ?? 0;

                unset($cnItem['rateValues']);
                if (isset($cnItem['rate'])) {
                    $rateParsed = json_decode($cnItem['rate'], true);
                    if (json_last_error() === JSON_ERROR_NONE && isset($rateParsed['rate_desc'])) {
                        $cnItem['rate'] = $rateParsed['rate_desc'];
                    }
                }
                $cnItems[] = $cnItem;
            }

            $creditNotePayload = [
                'sellerNTNCNIC' => $invoice->seller_ntn_cnic,
                'sellerBusinessName' => $invoice->seller_business_name,
                'sellerProvince' => $invoice->seller_province,
                'sellerAddress' => $this->cleanAddress($invoice->seller_address ?? ''),
                'buyerNTNCNIC' => $invoice->buyer_ntn_cnic,
                'buyerBusinessName' => $invoice->buyer_business_name,
                'buyerProvince' => $invoice->buyer_province,
                'buyerRegistrationType' => $invoice->buyer_registration_type,
                'buyerAddress' => $this->cleanAddress($invoice->buyer_address ?? ''),
                'invoiceType' => 'Credit Note', // FBR Document Type for reversal
                'invoiceDate' => now()->format('Y-m-d'),
                'invoiceRefNo' => $originalFbrNo, // References the original invoice being credited/reversed
                'items' => $cnItems
            ];

            // Handle unregistered supplier logic
            $creditNotePayload = $this->handleUnregisteredSupplier($creditNotePayload);

            if (!$user->use_sandbox && isset($creditNotePayload['scenarioId'])) {
                unset($creditNotePayload['scenarioId']);
            }

            Log::info('=== STEP 1: FBR CREDIT NOTE SUBMISSION ===', [
                'user_id' => $user->id,
                'original_fbr_no' => $originalFbrNo,
                'payload' => $creditNotePayload
            ]);

            $cnResult = $this->getFbrApiService()->postInvoiceData($user->fbr_access_token, $creditNotePayload);

            Log::info('=== STEP 1: FBR CREDIT NOTE RESPONSE ===', [
                'user_id' => $user->id,
                'original_fbr_no' => $originalFbrNo,
                'response' => $cnResult
            ]);

            // Validate Credit Note result
            $creditNoteNo = null;
            if ($cnResult['success'] ?? false) {
                $cnValidation = $cnResult['data']['validationResponse'] ?? null;
                if ($cnValidation && ($cnValidation['status'] ?? '') !== 'Valid') {
                    $errorDetails = '';
                    foreach ($cnValidation['invoiceStatuses'] ?? [] as $i => $st) {
                        if (($st['status'] ?? '') !== 'Valid') {
                            $errorDetails .= "Item " . ($i + 1) . ": " . ($st['error'] ?? '') . ". ";
                        }
                    }
                    $errMsg = $errorDetails ?: ($cnValidation['error'] ?? 'Credit Note validation failed');
                    return response()->json([
                        'success' => false,
                        'message' => 'FBR Credit Note (Reversal) validation failed: ' . $errMsg
                    ], 400);
                }
                $creditNoteNo = $cnResult['data']['invoiceNumber'] ?? ('CN-' . $originalFbrNo);
            } else {
                return response()->json([
                    'success' => false,
                    'message' => 'FBR Credit Note creation failed: ' . ($cnResult['message'] ?? 'Could not reverse original invoice on FBR.'),
                    'errors' => $cnResult['errors'] ?? null
                ], $cnResult['status_code'] ?? 400);
            }

            // =========================================================================
            // STEP 2: SUBMIT NEW CORRECTED INVOICE TO FBR
            // =========================================================================
            $invoiceData = $request->all();
            $buyerMobile = $request->input('buyerMobile');
            unset($invoiceData['_token'], $invoiceData['furtherexpense'], $invoiceData['title'], $invoiceData['notes'], $invoiceData['status'], $invoiceData['cid'], $invoiceData['user_id'], $invoiceData['buyerMobile'], $invoiceData['buyer_mobile']);

            if (!empty($invoiceData['sellerAddress'])) {
                $invoiceData['sellerAddress'] = $this->cleanAddress($invoiceData['sellerAddress']);
            }
            if (!empty($invoiceData['buyerAddress'])) {
                $invoiceData['buyerAddress'] = $this->cleanAddress($invoiceData['buyerAddress']);
            }

            // Ensure invoiceType is Sale Invoice (or user selection) and references original
            $invoiceData['invoiceType'] = $request->input('invoiceType') ?? 'Sale Invoice';
            $invoiceData['invoiceRefNo'] = $originalFbrNo;
            $invoiceData['items'] = $invoiceData['items'] ?? [];

            foreach ($invoiceData['items'] as &$item) {
                if (isset($item['furtherTax'])) $item['furtherTax'] = (float)$item['furtherTax'];
                if (isset($item['productDescription'])) $item['productDescription'] = $this->cleanAddress($item['productDescription']);
                if (isset($item['valueSalesExcludingST'])) $item['valueSalesExcludingST'] = (float)$item['valueSalesExcludingST'];
                if (isset($item['rateValues'])) $item['rateValues'] = (float)$item['rateValues'];
                if (isset($item['totalValues'])) $item['totalValues'] = (float)$item['totalValues'];
                if (isset($item['salesTaxApplicable'])) $item['salesTaxApplicable'] = (float)$item['salesTaxApplicable'];
                if (isset($item['quantity'])) $item['quantity'] = (float)$item['quantity'];

                foreach (['extraTax', 'sroScheduleNo', 'sroItemSerialNo'] as $field) {
                    $item[$field] = $item[$field] ?? '';
                }
                foreach (['fixedNotifiedValueOrRetailPrice', 'salesTaxWithheldAtSource', 'furtherTax', 'fedPayable', 'discount'] as $field) {
                    $item[$field] = $item[$field] ?? 0;
                }
            }

            $invoiceData = $this->handleUnregisteredSupplier($invoiceData);

            if (!$user->use_sandbox && isset($invoiceData['scenarioId'])) {
                unset($invoiceData['scenarioId']);
            }

            // Store/update buyer info (both Registered and Unregistered)
            if (!empty($invoiceData['buyerNTNCNIC'])) {
                try {
                    Buyer::updateOrCreate(
                        [
                            'ntn_cnic' => $invoiceData['buyerNTNCNIC'],
                            'cid' => $user->c_id
                        ],
                        [
                            'user_id' => $user->id,
                            'business_name' => $invoiceData['buyerBusinessName'] ?? '',
                            'address' => $invoiceData['buyerAddress'] ?? '',
                            'registration_type' => $invoiceData['buyerRegistrationType'] ?? '',
                            'province' => $invoiceData['buyerProvince'] ?? ''
                        ]
                    );
                } catch (\Exception $e) {
                    Log::warning('Failed to store buyer information during resubmit: ' . $e->getMessage());
                }
            }

            // Deep copy items for FBR API
            $fbrItems = json_decode(json_encode($invoiceData['items']), true);
            foreach ($fbrItems as &$item) {
                unset($item['rateValues']);
                if (isset($item['rate'])) {
                    $rateParsed = json_decode($item['rate'], true);
                    if (json_last_error() === JSON_ERROR_NONE && isset($rateParsed['rate_desc'])) {
                        $item['rate'] = $rateParsed['rate_desc'];
                    }
                }
                if (isset($item['saleType'])) {
                    $st = trim($item['saleType']);
                    $isNumeric = is_numeric($st) || ctype_digit((string)$st);
                    $isThirdSchedule = strcasecmp($st, 'Third Schedule Goods') === 0 || strcasecmp($st, '3rd Schedule Goods') === 0;
                    if ($isNumeric || $isThirdSchedule) {
                        try {
                            $fbrService = $this->getFbrApiService();
                            $ttRes = $fbrService->getTransactionTypeCodes($user->fbr_access_token);
                            if ($ttRes['success'] && !empty($ttRes['data'])) {
                                foreach ($ttRes['data'] as $tType) {
                                    $idVal = (string)($tType['transactioN_TYPE_ID'] ?? '');
                                    $desc = $tType['transactioN_DESC'] ?? '';
                                    if ($isNumeric && $idVal === (string)$st) {
                                        $item['saleType'] = $desc;
                                        break;
                                    } elseif ($isThirdSchedule && (stripos($desc, '3rd schedule') !== false || stripos($desc, 'third schedule') !== false || $idVal === '23')) {
                                        $item['saleType'] = $desc;
                                        break;
                                    }
                                }
                            }
                        } catch (\Exception $e) {
                            Log::warning('Failed to map saleType in resubmit: ' . $e->getMessage());
                        }
                    }
                }
            }

            $apiPayload = $invoiceData;
            $apiPayload['items'] = $fbrItems;

            Log::info('=== STEP 2: FBR NEW INVOICE SUBMISSION ===', [
                'user_id' => $user->id,
                'payload' => $apiPayload
            ]);

            $result = $this->getFbrApiService()->postInvoiceData($user->fbr_access_token, $apiPayload);

            if ($result['success'] ?? false) {
                $valResp = $result['data']['validationResponse'] ?? null;
                if ($valResp && ($valResp['status'] ?? '') !== 'Valid') {
                    $errorDetails = '';
                    foreach ($valResp['invoiceStatuses'] ?? [] as $i => $st) {
                        if (($st['status'] ?? '') !== 'Valid') {
                            $errorDetails .= "Item " . ($i + 1) . ": " . ($st['error'] ?? '') . ". ";
                        }
                    }
                    $errMsg = $errorDetails ?: ($valResp['error'] ?? 'Validation failed');
                    return response()->json([
                        'success' => false,
                        'message' => 'Credit Note was created (' . $creditNoteNo . '), but new invoice validation failed: ' . $errMsg
                    ], 400);
                }

                $newFbrNo = $result['data']['invoiceNumber'] ?? $originalFbrNo;

                // =========================================================================
                // STEP 3: UPDATE LOCAL DATABASE
                // =========================================================================
                $invoice->update([
                    'seller_ntn_cnic' => $request->input('sellerNTNCNIC'),
                    'seller_business_name' => $request->input('sellerBusinessName'),
                    'seller_province' => $request->input('sellerProvince'),
                    'seller_address' => $request->input('sellerAddress'),
                    'invoice_type' => $request->input('invoiceType') ?? 'Sale Invoice',
                    'invoice_date' => $request->input('invoiceDate'),
                    'invoice_ref_no' => $originalFbrNo,
                    'buyer_ntn_cnic' => $request->input('buyerNTNCNIC'),
                    'buyer_business_name' => $request->input('buyerBusinessName'),
                    'buyer_province' => $request->input('buyerProvince'),
                    'buyer_registration_type' => $request->input('buyerRegistrationType'),
                    'buyer_address' => $request->input('buyerAddress'),
                    'buyer_mobile' => $buyerMobile,
                    'items' => json_encode($request->input('items', [])),
                    'fbr_invoice_no' => $newFbrNo,
                    'expense_col' => $request->input('furtherexpense'),
                    'notes' => 'Original FBR #' . $originalFbrNo . ' reversed via Credit Note #' . $creditNoteNo . '. New FBR #' . $newFbrNo . ' issued on ' . now()->format('Y-m-d H:i:s')
                ]);

                Log::info('Invoice updated locally with Credit Note and New Invoice', [
                    'user_id' => $user->id,
                    'invoice_id' => $invoice->id,
                    'credit_note_no' => $creditNoteNo,
                    'new_fbr_no' => $newFbrNo
                ]);

                return response()->json([
                    'success' => true,
                    'message' => "Success! Original Invoice was reversed via FBR Credit Note ({$creditNoteNo}) and New Corrected FBR Invoice ({$newFbrNo}) was issued successfully!",
                    'data' => [
                        'credit_note_no' => $creditNoteNo,
                        'new_invoice_no' => $newFbrNo,
                        'fbr_response' => $result
                    ],
                    'redirect_url' => route('premiertax.sales.index')
                ]);
            } else {
                return response()->json([
                    'success' => false,
                    'message' => 'Credit Note was created (' . $creditNoteNo . '), but new invoice submission to FBR failed: ' . ($result['message'] ?? 'Unknown error'),
                    'errors' => $result['errors'] ?? null
                ], $result['status_code'] ?? 400);
            }

        } catch (\Exception $e) {
            Log::error('Invoice resubmission exception', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'An error occurred while resubmitting the invoice: ' . $e->getMessage()
            ], 500);
        }
    }
}