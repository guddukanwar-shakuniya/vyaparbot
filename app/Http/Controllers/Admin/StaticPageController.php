<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\StaticPage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Storage;

class StaticPageController extends Controller
{
    public function index()
    {
        try {
            $pages = StaticPage::orderBy('created_at', 'desc')->get();
            return response()->json(['success' => true, 'data' => $pages]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'page_name' => 'required|string|max:255|unique:static_pages,page_name',
            'page_title' => 'required|string|max:255',
            'page_content' => 'required',

            'featured_image' => 'nullable|image|mimes:jpeg,png,gif,webp|max:5120',

            'type' => 'nullable|string|in:general,blogs,legal',

        ]);



        if ($validator->fails()) {

            return response()->json(['success' => false, 'message' => $validator->errors()], 422);

        }



        try {

            $data = $request->only(['page_name','page_title','page_content', 'type']);



            // Handle featured image upload
            if ($request->hasFile('featured_image')) {
                $file = $request->file('featured_image');
                $path = $file->store('blogs', 'public');
                $data['featured_image'] = env('APP_URL').'/public/storage/' . $path;
            }

            $page = StaticPage::create($data);
            return response()->json(['success' => true, 'data' => $page]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function show($id)
    {
        try {
            $page = StaticPage::findOrFail($id);
            return response()->json(['success' => true, 'data' => $page]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 404);
        }
    }

    public function update(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'page_name' => 'required|string|max:255',
            'page_title' => 'required|string|max:255',
            'page_content' => 'required',

            'featured_image' => 'nullable|image|mimes:jpeg,png,gif,webp|max:5120',

            'type' => 'nullable|string|in:general,blogs,legal',

        ]);



        if ($validator->fails()) {

            return response()->json(['success' => false, 'message' => $validator->errors()], 422);

        }



        try {

            $page = StaticPage::findOrFail($id);

            $data = $request->only(['page_name','page_title','page_content', 'type']);



            // Handle featured image upload
            if ($request->hasFile('featured_image')) {
                // Delete old image if it exists
                if ($page->featured_image) {
                    $oldPath = str_replace(env('APP_URL').'/public/storage/', '', $page->featured_image);
                    Storage::disk('public')->delete($oldPath);
                }

                $file = $request->file('featured_image');
                $path = $file->store('blogs', 'public');
                $data['featured_image'] = env('APP_URL').'/public/storage/' . $path;
            }

            $page->update($data);
            return response()->json(['success' => true, 'data' => $page]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function destroy($id)
    {
        try {
            $page = StaticPage::findOrFail($id);
            $page->delete();
            return response()->json(['success' => true, 'message' => 'Page deleted']);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }
}