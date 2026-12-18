<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Http\Requests\CatalogFilterRequest;
use App\Http\Requests\ContactRequest;
use App\Models\Collection;
use App\Models\ContactMessage;
use App\Models\Product;
use App\Models\SiteContent;
use App\Models\Variant;
use App\Services\CurateStorefrontCollections;
use App\Support\LikePattern;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class StorefrontController extends Controller
{
    /** Collection tiles shown on the homepage, in display order. */
    private const HOME_COLLECTIONS = ['technical-jackets', 'tech-pants', 'layering-systems'];

    /** Broad collections that say little about similarity, ignored when ranking related products. */
    private const BROAD_COLLECTIONS = ['men', 'women', 'new-arrivals'];

    private const PRODUCTS_PER_PAGE = 12;

    public function home(): Response
    {
        $content = SiteContent::where('key', 'home')->firstOrFail()->value;
        $ids = $content['featured_product_ids'];
        $products = Product::where('active', true)->whereIn('id', $ids)
            ->with($this->cardRelations())->get()->keyBy('id');

        return Inertia::render('storefront/home', [
            'content' => $content,
            'collections' => Collection::where('active', true)->whereIn('slug', self::HOME_COLLECTIONS)->get()
                ->sortBy(fn ($collection) => array_search($collection->slug, self::HOME_COLLECTIONS))->values(),
            // Keep the merchant's chosen order and silently skip archived products.
            'featured' => collect($ids)->map(fn ($id) => $products->has($id) ? $this->card($products[$id]) : null)->filter()->values(),
        ]);
    }

    /**
     * Shared listing for /shop, /search and /collections/{slug}.
     */
    public function shop(CatalogFilterRequest $request, ?string $slug = null): Response
    {
        $filters = $request->validated();
        $collection = $slug ? Collection::where('slug', $slug)->where('active', true)->firstOrFail() : null;

        // Curated edits (e.g. Men/Women) have a hand-picked product order.
        $edits = app(CurateStorefrontCollections::class)->definitions();
        $routeIsEdit = isset($edits[$slug ?? '']);
        $editSlug = $routeIsEdit ? $slug : ($filters['collection'] ?? '');
        $curated = isset($edits[$editSlug]);
        $sort = $filters['sort'] ?? ($routeIsEdit ? 'curated' : 'newest');
        if ($sort === 'curated' && ! $curated) {
            $sort = 'newest';
        }

        $variantFilter = $this->variantFilter($filters);
        $query = Product::where('active', true)->whereHas('variants', $variantFilter)
            ->with(['images', 'variants' => fn ($q) => $variantFilter($q->orderBy('id'))])
            ->withMin(['variants as list_price' => $variantFilter], 'price_cents');
        foreach (array_filter([$collection?->slug, $filters['collection'] ?? null]) as $collectionSlug) {
            $query->whereHas('collections', fn ($q) => $q->where('slug', $collectionSlug)->where('active', true));
        }
        if (($filters['availability'] ?? '') === 'out-of-stock') {
            $query->whereDoesntHave('variants', fn ($q) => $variantFilter($q->where('stock', '>', 0)));
        }
        if (! empty($filters['q'])) {
            $term = LikePattern::contains(trim($filters['q']));
            $query->where(fn ($q) => $q->where('title', 'ilike', $term)->orWhere('description', 'ilike', $term));
        }
        $this->applySort($query, $sort, $curated ? $edits[$editSlug]['products'] : []);
        $page = $query->orderBy('id')->paginate(self::PRODUCTS_PER_PAGE)->withQueryString();
        $facets = Variant::where('active', true)->whereHas('product', fn ($q) => $q->where('active', true));

        return Inertia::render('storefront/shop', [
            'heading' => $collection?->title ?? ($request->is('search') ? 'Search' : 'All Products'),
            'description' => $collection?->description ?? 'Technical clothing for wherever next. All products and prices are fictional demo data.',
            'products' => collect($page->items())->map(fn ($product) => $this->card($product)),
            'pagination' => [
                'current' => $page->currentPage(), 'last' => $page->lastPage(), 'total' => $page->total(),
                'previous' => $page->previousPageUrl(), 'next' => $page->nextPageUrl(),
            ],
            'filters' => array_merge(
                ['q' => '', 'collection' => '', 'size' => '', 'color' => '', 'availability' => '', 'min_price' => null, 'max_price' => null],
                $filters,
                ['sort' => $sort],
            ),
            'curated' => $curated,
            'facets' => [
                'sizes' => (clone $facets)->distinct()->orderBy('size')->pluck('size'),
                'colors' => (clone $facets)->distinct()->orderBy('color')->pluck('color'),
            ],
            'collections' => Collection::where('active', true)->orderBy('title')->get(['slug', 'title']),
        ]);
    }

    public function suggestions(Request $request): JsonResponse
    {
        $validated = $request->validate(['q' => ['nullable', 'string', 'max:100']]);
        $term = trim($validated['q'] ?? '');
        if (mb_strlen($term) < 2) {
            return response()->json(['products' => []])->header('Cache-Control', 'no-store');
        }

        $pattern = LikePattern::contains($term);
        $products = Product::where('active', true)
            ->whereHas('variants', fn ($query) => $query->where('active', true))
            ->where(fn ($query) => $query->where('title', 'ilike', $pattern)->orWhere('description', 'ilike', $pattern))
            ->withMin(['variants as price' => fn ($query) => $query->where('active', true)], 'price_cents')
            ->orderBy('title')->orderBy('id')->limit(5)->get()
            ->map(fn ($product) => ['title' => $product->title, 'href' => '/products/'.$product->slug, 'price' => (int) $product->price]);

        return response()->json(['products' => $products])->header('Cache-Control', 'no-store');
    }

    public function product(Request $request, string $slug): Response
    {
        $product = Product::where('slug', $slug)->where('active', true)
            ->with([...$this->cardRelations(), 'collections' => fn ($q) => $q->where('active', true)])
            ->firstOrFail();

        // Rank in-stock products by how many specific collections they share with this one.
        $collectionIds = $product->collections->whereNotIn('slug', self::BROAD_COLLECTIONS)->pluck('id');
        $related = Product::where('active', true)->whereKeyNot($product->id)
            ->whereHas('variants', fn ($q) => $q->where('active', true)->where('stock', '>', 0))
            ->with($this->cardRelations())
            ->withCount(['collections as shared_collections_count' => fn ($q) => $q->whereIn('collections.id', $collectionIds)])
            ->orderByDesc('shared_collections_count')->orderByDesc('featured')->orderBy('id')->limit(4)->get();

        $requestedColor = $request->query('color');

        return Inertia::render('storefront/product', [
            'product' => [
                'id' => $product->id, 'slug' => $product->slug, 'title' => $product->title, 'description' => $product->description,
                'sizeGuide' => $product->size_guide, 'images' => $product->images->map->only(['id', 'url', 'alt', 'color']),
                'initialColor' => is_string($requestedColor) && $product->variants->contains('color', $requestedColor) ? $requestedColor : null,
                'variants' => $product->variants->map->only(['id', 'size', 'color', 'price_cents', 'stock', 'sku']),
                'collections' => $product->collections->map->only(['title', 'slug']),
            ],
            'related' => $related->map(fn ($item) => $this->card($item)),
        ]);
    }

    /**
     * Resolve the browser's recently viewed slugs to public product cards, keeping their order.
     */
    public function recent(Request $request): JsonResponse
    {
        $data = $request->validate(['slugs' => ['required', 'array', 'max:8'], 'slugs.*' => ['required', 'string', 'max:160']]);
        $slugs = array_values(array_unique($data['slugs']));
        $products = Product::where('active', true)->whereIn('slug', $slugs)
            ->whereHas('variants', fn ($q) => $q->where('active', true))
            ->with($this->cardRelations())->get()->keyBy('slug');

        $cards = collect($slugs)->filter(fn ($slug) => $products->has($slug))
            ->take(4)->map(fn ($slug) => $this->card($products[$slug]))->values();

        return response()->json(['products' => $cards])->header('Cache-Control', 'no-store');
    }

    public function information(Request $request): Response
    {
        return Inertia::render('storefront/information', [
            'page' => $request->path(),
            'guides' => $request->is('size-guide') ? Product::where('active', true)->orderBy('title')->get(['title', 'slug', 'size_guide']) : [],
        ]);
    }

    public function contact(ContactRequest $request): RedirectResponse
    {
        ContactMessage::create($request->validated());

        return back()->with('success', 'Demo message saved. This fictional store does not provide customer support or send email replies.');
    }

    /**
     * Constraint applied to variants for listing filters (size, color, price, stock).
     * Used both to select products and to load only the matching variants.
     */
    private function variantFilter(array $filters): Closure
    {
        return function ($query) use ($filters) {
            $query->where('active', true);
            foreach (['size', 'color'] as $field) {
                if (! empty($filters[$field])) {
                    $query->where($field, $filters[$field]);
                }
            }
            if (isset($filters['min_price'])) {
                $query->where('price_cents', '>=', $filters['min_price']);
            }
            if (isset($filters['max_price'])) {
                $query->where('price_cents', '<=', $filters['max_price']);
            }
            if (($filters['availability'] ?? '') === 'in-stock') {
                $query->where('stock', '>', 0);
            }
        };
    }

    /**
     * @param  list<string>  $curatedOrder  Product slugs in curated display order.
     */
    private function applySort(Builder $query, string $sort, array $curatedOrder): void
    {
        match ($sort) {
            'curated' => $this->orderByCuratedPosition($query, $curatedOrder),
            'price-asc' => $query->orderBy('list_price'),
            'price-desc' => $query->orderByDesc('list_price'),
            'name' => $query->orderBy('title'),
            default => $query->orderByDesc('created_at'),
        };
    }

    /**
     * Order by each slug's position in the curated list; products not listed go last.
     */
    private function orderByCuratedPosition(Builder $query, array $curatedOrder): void
    {
        $bindings = [];
        foreach ($curatedOrder as $position => $productSlug) {
            $bindings[] = $productSlug;
            $bindings[] = $position;
        }
        $cases = implode(' ', array_fill(0, count($curatedOrder), 'WHEN ? THEN ?'));
        $query->orderByRaw('CASE products.slug '.$cases.' ELSE '.count($curatedOrder).' END', $bindings);
    }

    /** Relations needed by card(): images and active variants in a stable order. */
    private function cardRelations(): array
    {
        return ['images', 'variants' => fn ($q) => $q->where('active', true)->orderBy('id')];
    }

    /**
     * Product card props shared by listings, the homepage, related products and recent history.
     * Expects images and the relevant variants to be eager-loaded.
     */
    private function card(Product $product): array
    {
        $inStock = $product->variants->filter(fn ($variant) => $variant->stock > 0);

        return [
            'id' => $product->id, 'slug' => $product->slug, 'title' => $product->title,
            'image' => $product->images->first()?->only(['url', 'alt']),
            'initialColor' => $product->images->first()?->color,
            'price' => $product->variants->min('price_cents'),
            'priceVaries' => $product->variants->min('price_cents') !== $product->variants->max('price_cents'),
            'available' => $inStock->isNotEmpty(),
            'colors' => $inStock->pluck('color')->unique()->values(),
            'colorOptions' => $inStock->groupBy('color')->map(function ($variants, $color) use ($product) {
                $image = $product->images->firstWhere('color', $color) ?? $product->images->firstWhere('color', null);

                return [
                    'color' => $color, 'image' => $image?->only(['url', 'alt']), 'price' => $variants->min('price_cents'),
                    'priceVaries' => $variants->min('price_cents') !== $variants->max('price_cents'),
                ];
            })->values(),
        ];
    }
}
