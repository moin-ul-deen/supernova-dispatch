<?php

use App\Mail\CarrierLeadMail;
use App\Models\Review;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
})->name('home');

Route::view('/services', 'pages.services')->name('services');
Route::view('/equipment', 'pages.equipment')->name('equipment');
Route::view('/about', 'pages.about')->name('about');
Route::view('/contact', 'pages.contact')->name('contact');

// Live Carrier Reviews Page + Admin Moderation Unlock
Route::get('/reviews', function (Request $request) {
    $reviews = Review::latest()->get();

    if ($request->query('logout_admin') === '1') {
        session()->forget('reviews_admin_unlocked');
        return redirect()->route('reviews');
    }

    $adminKey = (string) env('REVIEWS_ADMIN_KEY', '');
    if ($adminKey !== '' && $request->filled('admin') && hash_equals($adminKey, (string) $request->query('admin'))) {
        session(['reviews_admin_unlocked' => true]);
    }

    $isAdmin = (bool) session('reviews_admin_unlocked', false);
    $avgRating = $reviews->count() ? round($reviews->avg('rating'), 1) : 4.9;

    return view('pages.reviews', compact('reviews', 'isAdmin', 'avgRating'));
})->name('reviews');

// Instant AJAX Review Submission
Route::post('/reviews', function (Request $request) {
    if ($request->filled('website_url')) {
        return response()->json(['status' => 'ok'], 200);
    }

    $validated = $request->validate([
        'first_name'       => 'required|string|max:50',
        'last_name'        => 'required|string|max:50',
        'equipment_type'   => 'required|string|max:50',
        'custom_equipment' => 'required_if:equipment_type,Other|nullable|string|max:60',
        'lane_route'       => 'nullable|string|max:100',
        'rating'           => 'required|integer|min:1|max:5',
        'comment'          => 'required|string|min:10|max:800',
    ], [
        'custom_equipment.required_if' => 'Please enter your equipment type when selecting Other.',
    ]);

    $fullName = trim($validated['first_name'] . ' ' . $validated['last_name']);
    $finalEquipment = $validated['equipment_type'] === 'Other'
        ? trim((string) $validated['custom_equipment'])
        : $validated['equipment_type'];

    $initials = strtoupper(
        mb_substr(trim($validated['first_name']), 0, 1) .
        mb_substr(trim($validated['last_name']), 0, 1)
    );

    $review = Review::create([
        'reviewer_name'  => $fullName,
        'company_name'   => null,
        'equipment_type' => $finalEquipment,
        'lane_route'     => $validated['lane_route'] ?? null,
        'rating'         => $validated['rating'],
        'comment'        => $validated['comment'],
    ]);

    return response()->json([
        'status'  => 'success',
        'message' => 'Thank you! Your review is now live on Supernova Dispatch.',
        'review'  => [
            'id'             => $review->id,
            'reviewer_name'  => e($review->reviewer_name),
            'subtitle'       => 'Verified Owner-Operator',
            'equipment_type' => e($review->equipment_type),
            'filter_key'     => in_array($review->equipment_type, ['Dry Van', 'Reefer', 'Flatbed', 'Box Truck'])
                                    ? $review->equipment_type
                                    : 'Other',
            'lane_route'     => e($review->lane_route ?: 'Nationwide US Lanes'),
            'rating'         => (int) $review->rating,
            'comment'        => e($review->comment),
            'created_human'  => 'Just now',
            'initials'       => $initials ?: 'SD',
        ],
    ]);
})->name('reviews.store');

// Admin-Only Spam Review Delete
Route::delete('/reviews/{review}', function (Review $review) {
    if (!session('reviews_admin_unlocked', false)) {
        return response()->json(['message' => 'Unauthorized'], 403);
    }

    $review->delete();

    return response()->json(['status' => 'deleted']);
})->name('reviews.destroy');

// Fleet Setup & Carrier Onboarding Form Submission (AJAX + Fallback)
Route::post('/fleet-setup', function (Request $request) {
    $validated = $request->validate([
        'full_name'       => 'required|string|max:120',
        'company_name'    => 'nullable|string|max:120',
        'phone'           => 'required|string|max:30',
        'email'           => 'required|email|max:120',
        'mc_number'       => 'nullable|string|max:40',
        'equipment_type'  => 'required|string|max:50',
        'preferred_lanes' => 'nullable|string|max:200',
        'notes'           => 'nullable|string|max:1000',
    ]);

    try {
        $recipient = env('DISPATCH_ADMIN_EMAIL', 'admin@supernovasol.com');
        Mail::to($recipient)->send(new CarrierLeadMail($validated));
    } catch (\Throwable $e) {
        Log::error('Carrier Lead Email Failed: ' . $e->getMessage(), $validated);

        $errorMsg = 'Could not submit right now. Please call our 24/7 desk directly at (505)-631-7307.';
        if ($request->expectsJson()) {
            return response()->json(['status' => 'error', 'message' => $errorMsg], 500);
        }
        return back()->withInput()->withErrors(['mail_error' => $errorMsg]);
    }

    $message = 'Application received! A senior Supernova dispatcher will call you within 15 minutes with live loads.';

    if ($request->expectsJson()) {
        return response()->json([
            'status'  => 'success',
            'message' => $message,
        ]);
    }

    return back()->with('setup_success', $message);
})->name('fleet.setup');