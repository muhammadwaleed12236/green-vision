<?php

namespace App\Http\Controllers;

use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ProductController extends Controller
{
    public function product()
    {
        if (! Auth::check()) {
            return redirect()->back();
        }

        $user = Auth::user();

        if ($user->usertype === 'admin') {
            $products = Product::where('admin_or_user_id', $user->id)
                               ->whereNull('deleted_at')
                               ->get();
            $units = \App\Models\Unit::all();

            return view('admin_panel.product.add_product', compact('products', 'units'));

        } elseif ($user->usertype === 'distributor') {
            $products = \App\Models\DistributorProduct::where('distributor_id', $user->user_id)->get();
            $units    = \App\Models\Unit::all();

            return view('admin_panel.product.distributor_product_stock', compact('products', 'units'));
        }

        return redirect()->back();
    }

    public function store_product(Request $request)
    {
        $request->validate([
            'item_name'       => 'required|string|max:255',
            'wholesale_price' => 'required|numeric|min:0',
            'retail_price'    => 'required|numeric|min:0',
            'stock'           => 'required|integer|min:0',
        ]);

        $itemName = trim($request->item_name);

        // Check if an active product with same name already exists for this user — restock & average price
        $existing = Product::where('admin_or_user_id', Auth::id())
                           ->whereRaw('LOWER(TRIM(item_name)) = ?', [mb_strtolower($itemName)])
                           ->whereNull('deleted_at')
                           ->first();

        if ($existing) {
            if ($request->filled('unit')) {
                $existing->unit = $request->unit;
            }
            if ($request->filled('retail_price')) {
                $existing->retail_price = $request->retail_price;
            }
            if ($request->hasFile('image')) {
                $existing->image = $this->storeProductImage($request->file('image'));
            }
            $existing->applyStockWithWeightedAverage((int) $request->stock, (float) $request->wholesale_price);

            $message = 'Product restocked and average price updated successfully';

            if ($request->ajax()) {
                return response()->json([
                    'status'  => 'success',
                    'message' => $message,
                ]);
            }

            return back()->with('success', $message);
        }

        $data = [
            'admin_or_user_id' => Auth::id(),
            'item_name'        => $itemName,
            'unit'             => $request->unit,
            'wholesale_price'  => $request->wholesale_price,
            'retail_price'     => $request->retail_price,
            'initial_stock'    => $request->stock,
        ];

        if ($request->hasFile('image')) {
            $data['image'] = $this->storeProductImage($request->file('image'));
        }

        // Check if a soft-deleted product with same name exists for this user — restore it
        $trashed = Product::withTrashed()
                          ->where('admin_or_user_id', Auth::id())
                          ->whereRaw('LOWER(TRIM(item_name)) = ?', [mb_strtolower($itemName)])
                          ->whereNotNull('deleted_at')
                          ->first();

        if ($trashed) {
            $trashed->restore();
            $trashed->update($data);
        } else {
            // Generate a unique item code and create new product
            $data['item_code'] = Product::generateItemcodeNo();
            Product::create($data);
        }

        if ($request->ajax()) {
            return response()->json([
                'status'  => 'success',
                'message' => 'Product added successfully',
            ]);
        }

        return back()->with('success', 'Product added successfully');
    }

    public function update_product(Request $request)
    {
        $request->validate([
            'product_id'      => 'required|exists:products,id',
            'item_name'       => 'required|string|max:255',
            'wholesale_price' => 'required|numeric|min:0',
            'retail_price'    => 'required|numeric|min:0',
            'stock'           => 'required|integer|min:0',
        ]);

        $data = [
            'item_name'       => $request->item_name,
            'unit'            => $request->unit,
            'wholesale_price' => $request->wholesale_price,
            'retail_price'    => $request->retail_price,
            'initial_stock'   => $request->stock,
        ];

        if ($request->hasFile('image')) {
            $oldProduct = Product::find($request->product_id);

            if ($oldProduct && $oldProduct->image) {
                $oldPath = public_path('storage/' . $oldProduct->image);
                if (file_exists($oldPath)) {
                    @unlink($oldPath);
                }
            }

            $data['image'] = $this->storeProductImage($request->file('image'));
        }

        Product::where('id', $request->product_id)->update($data);

        if ($request->ajax()) {
            return response()->json([
                'status'  => 'success',
                'message' => 'Product updated successfully',
            ]);
        }

        return redirect()->back()->with('success', 'Product updated successfully');
    }

    public function edit($id)
    {
        $product  = Product::findOrFail($id);
        $products = Product::all();

        return view('admin_panel.product.edit_product', compact('product', 'products'));
    }

    public function delete($id)
    {
        $product = Product::find($id);

        if (! $product) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Product not found.',
            ]);
        }

        if ($product->image) {
            $oldPath = public_path('storage/' . $product->image);
            if (file_exists($oldPath)) {
                @unlink($oldPath);
            }
        }

        $product->delete();

        return response()->json([
            'status'  => 'success',
            'message' => 'Product deleted successfully.',
        ]);
    }

    public function store_unit(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
        ]);

        $unit = \App\Models\Unit::create([
            'name'             => $request->name,
            'admin_or_user_id' => Auth::id(),
        ]);

        return response()->json([
            'status' => 'success',
            'unit'   => $unit,
        ]);
    }

    protected function storeProductImage($file)
    {
        $dir = public_path('storage/products');

        if (! file_exists($dir)) {
            mkdir($dir, 0777, true);
        }

        $filename = time() . '_' . preg_replace('/[^a-zA-Z0-9.]/', '_', $file->getClientOriginalName());

        $file->move($dir, $filename);

        return 'products/' . $filename;
    }
}