<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PluginReleaseController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->authorizeView($request);
        $settings = DB::table('plugin_settings')->where('id', 1)->first();

        return response()->json([
            'data' => DB::table('plugin_releases')->orderByDesc('created_at')->get()->map(fn (object $release): array => [
                'id' => $release->id,
                'version' => $release->version,
                'file_size' => (int) $release->file_size,
                'created_at' => $release->created_at,
            ]),
            'minimum_version' => $settings?->minimum_version,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeManagement($request);
        $data = $request->validate([
            'version' => ['required', 'string', 'max:64', 'regex:/^\d+\.\d+\.\d+(?:[-+][A-Za-z0-9.-]+)?$/', 'unique:plugin_releases,version'],
            'file' => ['required', 'file', 'max:51200'],
        ]);
        if (strtolower($request->file('file')->getClientOriginalExtension()) !== 'jar') {
            throw ValidationException::withMessages(['file' => 'Upload a .jar plugin file.']);
        }

        $path = $request->file('file')->store('plugin-releases', 'local');
        DB::table('plugin_releases')->insert([
            'version' => $data['version'],
            'file_path' => $path,
            'file_size' => $request->file('file')->getSize(),
            'uploaded_by' => $request->user()->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['message' => 'Plugin release uploaded.'], 201);
    }

    public function minimum(Request $request): JsonResponse
    {
        $this->authorizeManagement($request);
        $data = $request->validate([
            'minimum_version' => ['present', 'nullable', 'string', 'max:64', 'exists:plugin_releases,version'],
        ]);
        DB::table('plugin_settings')->where('id', 1)->update([
            'minimum_version' => $data['minimum_version'] ?? null,
            'updated_at' => now(),
        ]);

        return response()->json(['minimum_version' => $data['minimum_version'] ?? null]);
    }

    public function download(Request $request, int $id): StreamedResponse
    {
        $this->authorizeView($request);
        $release = DB::table('plugin_releases')->find($id);
        abort_unless($release && Storage::disk('local')->exists($release->file_path), 404);

        return Storage::disk('local')->download($release->file_path, 'voxelads-plugin-'.$release->version.'.jar');
    }

    private function authorizeView(Request $request): void
    {
        abort_unless($request->user()->adminCan('admin.plugins.view') || $request->user()->adminCan('admin.plugins.manage'), 403, 'Your role cannot view plugin releases.');
    }

    private function authorizeManagement(Request $request): void
    {
        abort_unless($request->user()->adminCan('admin.plugins.manage'), 403, 'Your role cannot manage plugin releases.');
    }
}
