<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PricingRule;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class PricingController extends Controller
{
    public function index()
    {
        return PricingRule::orderBy('name')->get();
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:128',
            'rule_type' => 'required|string|max:64',
            'params' => 'nullable|array',
            'active' => 'boolean',
        ]);

        $rule = PricingRule::create($validated);

        return response()->json($rule, Response::HTTP_CREATED);
    }

    public function update(Request $request, PricingRule $pricingRule)
    {
        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:128',
            'rule_type' => 'sometimes|required|string|max:64',
            'params' => 'nullable|array',
            'active' => 'boolean',
        ]);

        $pricingRule->update($validated);

        return $pricingRule;
    }

    public function quote(Request $request)
    {
        $validated = $request->validate([
            'items' => 'required|array|min:1',
            'items.*.paper_size' => 'required|string',
            'items.*.color_mode' => 'required|string',
            'items.*.copies' => 'required|integer|min:1',
            'items.*.media_type' => 'required|string|in:document,photo',
            'items.*.binding' => 'nullable|string',
            'items.*.lamination_tag' => 'nullable|string',
            'items.*.sides' => 'nullable|string',
            'delivery' => 'nullable|array',
            'delivery.option' => 'nullable|string',
        ]);

        $rules = PricingRule::where('active', true)->get()->groupBy('rule_type');

        $breakdown = [];
        $total = 0;

        foreach ($validated['items'] as $index => $item) {
            $copies = $item['copies'];
            $paperSize = $item['paper_size'];
            $colorMode = $item['color_mode'];
            $mediaType = $item['media_type'];
            $binding = Arr::get($item, 'binding');
            $laminationTag = Arr::get($item, 'lamination_tag');

            $perCopy = $this->matchRule($rules->get('per_copy', collect()), [
                'paper_size' => $paperSize,
                'color_mode' => $colorMode,
                'media_type' => $mediaType,
            ], 1.0);

            $itemTotal = $copies * $perCopy;

            if ($binding && $binding !== 'none') {
                $itemTotal += $this->matchRule($rules->get('binding_fee', collect()), [
                    'binding' => $binding,
                ], 0.0);
            }

            if ($laminationTag && $laminationTag !== 'none') {
                $itemTotal += $this->matchRule($rules->get('lamination_fee', collect()), [
                    'lamination_tag' => $laminationTag,
                ], 0.0) * $copies;
            }

            $breakdown[] = [
                'item_index' => $index,
                'copies' => $copies,
                'paper_size' => $paperSize,
                'color_mode' => $colorMode,
                'media_type' => $mediaType,
                'binding' => $binding,
                'lamination_tag' => $laminationTag,
                'per_copy' => round($perCopy, 2),
                'subtotal' => round($itemTotal, 2),
            ];

            $total += $itemTotal;
        }

        if ($deliveryOption = Arr::get($validated, 'delivery.option')) {
            $deliveryFee = $this->matchRule($rules->get('delivery_fee', collect()), [
                'option' => $deliveryOption,
            ], 0.0);

            $breakdown[] = [
                'type' => 'delivery',
                'option' => $deliveryOption,
                'subtotal' => round($deliveryFee, 2),
            ];

            $total += $deliveryFee;
        }

        return response()->json([
            'total' => round($total, 2),
            'breakdown' => $breakdown,
        ]);
    }

    private function matchRule(Collection $rules, array $criteria, float $default): float
    {
        $rule = $rules->first(function (PricingRule $rule) use ($criteria) {
            $params = collect($rule->params ?? []);

            foreach ($criteria as $key => $value) {
                if ($params->has($key)) {
                    $expected = $params->get($key);

                    if (is_array($expected)) {
                        if (! in_array($value, $expected, true)) {
                            return false;
                        }
                    } elseif (Str::lower((string) $expected) !== Str::lower((string) $value)) {
                        return false;
                    }
                }
            }

            return true;
        });

        if (! $rule) {
            return $default;
        }

        $price = Arr::get($rule->params, 'price', $default);

        return (float) $price;
    }
}
