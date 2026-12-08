<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Blog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BlogApiController extends Controller
{
    /**
     * Get paginated list of blog articles with filters
     */
    public function index(Request $request)
    {
        $query = Blog::published();

        // Filter by category
        if ($request->filled('category') && strtolower($request->category) !== 'all') {
            $category = trim($request->category);
            $query->where(function ($query) use ($category): void {
                $query->where('category', $category)->orWhere('category_bn', $category);
            });
        }

        // Filter by featured
        if ($request->boolean('featured')) {
            $query->featured();
        }

        // Search in title or summary
        if ($request->filled('search')) {
            $search = trim($request->search);
            $query->where(function ($q) use ($search) {
                $q->where('title', 'LIKE', "%{$search}%")
                    ->orWhere('summary', 'LIKE', "%{$search}%")
                    ->orWhere('title_bn', 'LIKE', "%{$search}%")
                    ->orWhere('summary_bn', 'LIKE', "%{$search}%")
                    ->orWhere('author_name', 'LIKE', "%{$search}%");
            });
        }

        // Filter by tag
        if ($request->filled('tag')) {
            $tag = trim($request->tag);
            $query->where(function ($q) use ($tag) {
                $q->whereJsonContains('tags', $tag)
                    ->orWhereJsonContains('tags_bn', $tag)
                    ->orWhere('tags', 'LIKE', "%{$tag}%");
            });
        }

        $perPage = max(1, min(50, (int) $request->input('per_page', 9)));
        $blogs = $query->orderByDesc('published_at')->orderByDesc('id')->paginate($perPage);
        $blogs->getCollection()->transform(fn (Blog $blog): Blog => $this->localizeBlog($blog));

        return ApiResponse::success($blogs, 'Blog articles retrieved successfully');
    }

    /**
     * Get single blog article details by slug or id, with related articles
     */
    public function show(string $slugOrId)
    {
        $blog = Blog::published()
            ->where(function ($q) use ($slugOrId) {
                $q->where('slug', $slugOrId)
                    ->orWhere('id', $slugOrId);
            })
            ->first();

        if (! $blog) {
            return ApiResponse::error('Blog article not found', 404);
        }

        // Increment view count quietly
        try {
            $blog->increment('views_count');
        } catch (\Throwable $e) {
        }

        // Fetch related articles in the same category or latest
        $related = Blog::published()
            ->where('id', '!=', $blog->id)
            ->where(function ($q) use ($blog) {
                $q->where('category', $blog->category);
            })
            ->orderByDesc('published_at')
            ->take(3)
            ->get();

        if ($related->isEmpty()) {
            $related = Blog::published()
                ->where('id', '!=', $blog->id)
                ->orderByDesc('published_at')
                ->take(3)
                ->get();
        }

        $blog = $this->localizeBlog($blog);
        $related->transform(fn (Blog $relatedBlog): Blog => $this->localizeBlog($relatedBlog));

        return ApiResponse::success([
            'post' => $blog,
            'related' => $related,
        ], 'Blog article details retrieved successfully');
    }

    /**
     * Get list of categories with post counts
     */
    public function categories()
    {
        $categoryExpression = app()->getLocale() === 'bn'
            ? "COALESCE(NULLIF(category_bn, ''), category)"
            : 'category';

        $categories = Blog::published()
            ->select(DB::raw("{$categoryExpression} as category"), DB::raw('count(*) as count'))
            ->groupBy(DB::raw($categoryExpression))
            ->orderByDesc('count')
            ->get();

        return ApiResponse::success($categories, 'Blog categories retrieved successfully');
    }

    private function localizeBlog(Blog $blog): Blog
    {
        if (app()->getLocale() !== 'bn') {
            return $blog;
        }

        $blog = clone $blog;
        foreach (['title', 'summary', 'content', 'category', 'tags', 'seo_title', 'seo_description'] as $field) {
            $localizedField = "{$field}_bn";
            $localizedValue = $blog->getAttribute($localizedField);

            if ($localizedValue !== null && $localizedValue !== '' && $localizedValue !== []) {
                $blog->setAttribute($field, $localizedValue);
            } elseif (in_array($field, ['seo_title', 'seo_description'], true)) {
                // Let the customer page fall back to the localized article
                // title/summary instead of reusing English SEO copy in Bangla.
                $blog->setAttribute($field, null);
            }
        }

        return $blog;
    }
}
