<?php

namespace App\Modules\ReportsCenter\Controllers;

use App\Modules\ReportsCenter\Repositories\Contracts\PreferenceRepository;
use App\Modules\ReportsCenter\Support\ReportScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use JsonException;

final class ReportPrefsController
{
    private const KEY_RULE = 'required|string|max:150|starts_with:rc.';

    public function __construct(private ReportScope $scope, private PreferenceRepository $preferences) {}

    public function show(Request $request): JsonResponse
    {
        $this->scope->authorize();
        $key = $request->validate(['key' => self::KEY_RULE])['key'];

        return response()->json(['key' => $key, 'value' => $this->preferences->get($request->user()->id, $key)]);
    }

    public function update(Request $request): JsonResponse
    {
        $this->scope->authorize();
        try {
            // Preserve a JSON object's shape, including an empty object or numeric property names.
            $input = $request->isJson()
                ? (array) json_decode($request->getContent(), flags: JSON_THROW_ON_ERROR)
                : $request->post();
            $data = Validator::make($input, ['key' => self::KEY_RULE, 'value' => 'present'])->validate();
            $json = json_encode($data['value'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        } catch (JsonException) {
            throw ValidationException::withMessages(['value' => __('reports_center.invalid_preference')]);
        }
        if (strlen($json) > 20 * 1024) {
            throw ValidationException::withMessages(['value' => __('reports_center.invalid_preference')]);
        }

        $this->preferences->put($request->user()->id, $data['key'], $json);

        return response()->json(['key' => $data['key'], 'value' => $data['value']]);
    }
}
