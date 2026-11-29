<?php

namespace App\Http\Controllers;

use App\Exceptions\InsufficientStock;
use App\Exceptions\InvalidCartState;
use App\Http\Requests\StorefrontShopCartAddRequest;
use App\Http\Requests\StorefrontShopCartUpdateRequest;
use App\Models\Product;
use App\Services\CartService;
use App\Storefront\StorefrontCartPageBuilder;
use App\Storefront\StorefrontCheckoutError;
use App\Storefront\StorefrontGuestCart;
use App\Storefront\StorefrontLocale;
use App\Storefront\StorefrontQuantity;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StorefrontShopCartController extends Controller
{
    public function __construct(private readonly CartService $carts) {}

    public function index(Request $request, StorefrontCartPageBuilder $pages): View
    {
        return view('storefront.shop-cart', $pages->viewData($request->session()));
    }

    public function store(StorefrontShopCartAddRequest $request, StorefrontGuestCart $guestCart): RedirectResponse
    {
        try {
            $product = $this->product((int) $request->validated('product_id'));
            DB::transaction(function () use ($request, $guestCart, $product): void {
                $cart = $guestCart->active($request->session());
                $this->carts->addItem($cart, $product, (int) $request->validated('quantity'), StorefrontQuantity::MAX_PER_PRODUCT);
            });

            return redirect()
                ->route('storefront.shop.cart')
                ->with('storefront_cart_notice', StorefrontLocale::text('cart_added'));
        } catch (InvalidCartState|InsufficientStock|StorefrontCheckoutError $exception) {
            return $this->cartError(StorefrontCheckoutError::message($exception));
        }
    }

    public function update(StorefrontShopCartUpdateRequest $request, int $product, StorefrontGuestCart $guestCart): RedirectResponse
    {
        try {
            $cart = $guestCart->current($request->session());
            if ($cart === null) {
                return $this->cartError(StorefrontLocale::text('stale_cart'));
            }

            $this->carts->setItemQuantity(
                $cart,
                $this->product($product),
                (int) $request->validated('quantity'),
            );

            return redirect()
                ->route('storefront.shop.cart')
                ->with('storefront_cart_notice', StorefrontLocale::text('cart_updated'));
        } catch (InvalidCartState|InsufficientStock|StorefrontCheckoutError $exception) {
            return $this->cartError(StorefrontCheckoutError::message($exception));
        }
    }

    public function destroy(Request $request, int $product, StorefrontGuestCart $guestCart): RedirectResponse
    {
        try {
            $cart = $guestCart->current($request->session());
            if ($cart === null) {
                return $this->cartError(StorefrontLocale::text('stale_cart'));
            }

            $this->carts->removeItem($cart, $this->product($product));

            return redirect()
                ->route('storefront.shop.cart')
                ->with('storefront_cart_notice', StorefrontLocale::text('cart_removed'));
        } catch (InvalidCartState|InsufficientStock|StorefrontCheckoutError $exception) {
            return $this->cartError(StorefrontCheckoutError::message($exception));
        }
    }

    private function product(int $productId): Product
    {
        $product = Product::withTrashed()->find($productId);
        if ($product === null) {
            throw new StorefrontCheckoutError('product_unavailable');
        }

        return $product;
    }

    private function cartError(string $message): RedirectResponse
    {
        return redirect()
            ->route('storefront.shop.cart')
            ->with('storefront_cart_error', $message)
            ->withErrors(['cart' => $message]);
    }
}
