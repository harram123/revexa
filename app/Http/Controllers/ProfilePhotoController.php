<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\{ImageOptimizer,UploadGuard};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ProfilePhotoController
{
    private const TYPES = ['image/jpeg'=>'jpg', 'image/png'=>'png', 'image/webp'=>'webp'];

    private function active(Request $request): User
    {
        $user = $request->user();
        abort_unless($user && $user->status === 'active', 403);
        return $user;
    }

    public function store(Request $request)
    {
        $user = $this->active($request);
        $request->validate(['photo'=>'required|file|max:2048|mimes:jpg,jpeg,png,webp']);
        $file = $request->file('photo');
        $mime = $file->getMimeType();
        $info = @getimagesize($file->getPathname());
        $ext = strtolower($file->getClientOriginalExtension());
        $extension = self::TYPES[$mime] ?? null;
        if (!$extension || !$info || ($info['mime'] ?? null) !== $mime
            || !in_array($ext, $extension === 'jpg' ? ['jpg','jpeg'] : [$extension], true)
            || $info[0] < 1 || $info[1] < 1 || $info[0] > 4096 || $info[1] > 4096) {
            throw ValidationException::withMessages(['photo'=>'Upload a valid JPG, PNG or WEBP image (maximum 2 MB and 4096 × 4096 pixels).']);
        }

        UploadGuard::scanProfilePhoto($file);
        $disk = Storage::disk('local');
        $folder = 'profile-photos/'.$user->id;
        $filename = Str::uuid().'.'.$extension;
        $path = $folder.'/'.$filename;
        try {
            try { $optimized = ImageOptimizer::resize((string)file_get_contents($file->getPathname()),512,$mime); } catch (\Throwable $e) { $optimized = null; }
            $stored = $optimized !== null ? $disk->put($path,$optimized,['visibility'=>'private']) : $disk->putFileAs($folder,$file,$filename,['visibility'=>'private']) === $path;
            if (!$stored) {
                throw new \RuntimeException('Profile photo storage failed.');
            }
            // Lock the current user's row, so simultaneous uploads/removals cannot delete a newer photo.
            [$updated, $previous] = DB::transaction(function () use ($user, $path) {
                $locked = User::lockForUpdate()->findOrFail($user->id);
                abort_unless($locked->status === 'active', 403);
                $previous = $locked->profile_photo_path;
                $locked->forceFill(['profile_photo_path'=>$path])->save();
                return [$locked, $previous];
            });
        } catch (\Throwable $error) {
            $this->deleteStoredPhoto((int)$user->id, $path);
            throw $error;
        }
        $this->deleteStoredPhoto((int)$user->id, $previous);
        return response()->json($updated);
    }

    public function destroy(Request $request)
    {
        $user = $this->active($request);
        [$updated, $previous] = DB::transaction(function () use ($user) {
            $locked = User::lockForUpdate()->findOrFail($user->id);
            abort_unless($locked->status === 'active', 403);
            $previous = $locked->profile_photo_path;
            if ($previous !== null) $locked->forceFill(['profile_photo_path'=>null])->save();
            return [$locked, $previous];
        });
        $this->deleteStoredPhoto((int)$user->id, $previous);
        return response()->json($updated);
    }

    private function deleteStoredPhoto(int $id, ?string $path): void
    {
        if (!User::profilePhotoVersion($id, $path)) return;
        try {
            if (!Storage::disk('local')->delete($path)) report(new \RuntimeException('Unable to clean up previous profile photo.'));
        } catch (\Throwable $error) {
            // The DB now points at the new photo (or null); cleanup failure must not break that profile.
            report($error);
        }
    }

    public function show(Request $request, User $p, string $version)
    {
        $viewer = $this->active($request);
        $canManage = ($viewer->role === 'admin' && in_array($p->role, ['hr','employee'], true))
            || ($viewer->role === 'hr' && $viewer->allowsWorkspace('people.view') && $p->role === 'employee');
        abort_unless($viewer->id === $p->id || ($viewer->allowsWorkspace('messenger.access') && $viewer->canChat($p)) || $canManage, 403);
        $path = $p->profile_photo_path;
        abort_unless(User::profilePhotoVersion((int)$p->id, $path) === $version, 404);
        $disk = Storage::disk('local');
        abort_unless($disk->exists($path), 404);
        $mime = array_search(pathinfo($version, PATHINFO_EXTENSION), self::TYPES, true);
        $response = $disk->response($path, 'profile-photo.'.pathinfo($version, PATHINFO_EXTENSION), [
            'Content-Type'=>$mime,
            'X-Content-Type-Options'=>'nosniff',
            'Cache-Control'=>'private, no-cache, max-age=0, must-revalidate',
            'Cross-Origin-Resource-Policy'=>'same-origin',
        ], 'inline');
        // Versioned URLs prevent stale avatars; a conditional request still checks permission first.
        $response->setEtag($version);
        $response->isNotModified($request);
        return $response;
    }
}
