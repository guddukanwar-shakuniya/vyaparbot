<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\FAQ;
use Illuminate\Http\Request;

class FAQController extends Controller
{
    public function index()
    {
        try {
            $faqs = FAQ::latest()->get();

            return response()->json([
                'success' => true,
                'data' => $faqs
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch FAQs'.$e->getMessage()
            ], 500);
        }
    }

    public function store(Request $request)
    {
        try {
            $validated = $request->validate([
                'question' => 'required|string|max:500',
                'type' => 'required|string',
                'answer' => 'required|string'
            ]);
        
            $faq = FAQ::create($validated);

            return response()->json([
                'success' => true,
                'message' => 'FAQ added successfully',
                'data' => $faq
            ], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->errors()
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to add FAQ'
            ], 500);
        }
    }

    public function show(FAQ $faq)
    {
        return response()->json([
            'success' => true,
            'data' => $faq
        ]);
    }

    public function update(Request $request, FAQ $faq)
    {
        try {
            $validated = $request->validate([
                'question' => 'required|string|max:500',
                'type' => 'string',
                'answer' => 'required|string'
            ]);

            $faq->update($validated);

            return response()->json([
                'success' => true,
                'message' => 'FAQ updated successfully',
                'data' => $faq
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->errors()
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to update FAQ'
            ], 500);
        }
    }

    public function destroy(FAQ $faq)
    {
        try {
            $faq->delete();

            return response()->json([
                'success' => true,
                'message' => 'FAQ deleted successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete FAQ'
            ], 500);
        }
    }
}
