<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class ProfilePhotoStorage
{
    public function store(UploadedFile $photo): string
    {
        if (config('services.profile_photo_storage.driver') === 'vercel_blob') {
            return $this->storeInVercelBlob($photo);
        }

        $path = $photo->store('profile-photos', 'public');
        if (!is_string($path) || $path === '') {
            throw new RuntimeException('Unable to save profile photo.');
        }

        return $path;
    }

    public function delete(?string $path): bool
    {
        if (!$path) {
            return true;
        }

        if ($this->isVercelBlobUrl($path)) {
            $token = $this->token();

            Http::timeout(15)
                ->withToken($token)
                ->withHeaders($this->blobHeaders($token))
                ->post('https://vercel.com/api/blob/delete', ['urls' => [$path]])
                ->throw();

            return true;
        }

        return Storage::disk('public')->delete($path);
    }

    public function isVercelBlobUrl(string $path): bool
    {
        $host = parse_url($path, PHP_URL_HOST);

        return is_string($host)
            && str_ends_with($host, '.public.blob.vercel-storage.com')
            && str_starts_with($path, 'https://');
    }

    private function storeInVercelBlob(UploadedFile $photo): string
    {
        $token = $this->token();
        $pathname = $photo->hashName('profile-photos');
        $mimeType = $photo->getMimeType() ?: 'application/octet-stream';
        $contents = file_get_contents($photo->getRealPath());
        if ($contents === false) {
            throw new RuntimeException('Unable to read the uploaded profile photo.');
        }

        $url = 'https://vercel.com/api/blob/?' . http_build_query(['pathname' => $pathname]);
        $response = Http::timeout(30)
            ->withToken($token)
            ->withHeaders([
                ...$this->blobHeaders($token),
                'x-vercel-blob-access' => 'public',
                'x-content-type' => $mimeType,
                'x-cache-control-max-age' => '2592000',
            ])
            ->withBody($contents, $mimeType)
            ->put($url)
            ->throw();

        $blobUrl = $response->json('url');
        if (!is_string($blobUrl) || !$this->isVercelBlobUrl($blobUrl)) {
            throw new RuntimeException('Vercel Blob returned an invalid profile photo URL.');
        }

        return $blobUrl;
    }

    private function token(): string
    {
        $token = config('services.vercel_blob.token');
        if (!is_string($token) || !str_starts_with($token, 'vercel_blob_rw_')) {
            throw new RuntimeException('Configure a Vercel Blob read-write token before uploading profile photos.');
        }

        return $token;
    }

    private function blobHeaders(string $token): array
    {
        $storeId = explode('_', $token)[3] ?? null;
        if (!is_string($storeId) || $storeId === '') {
            throw new RuntimeException('The configured Vercel Blob token does not contain a store ID.');
        }

        return [
            'x-api-version' => '13',
            'x-vercel-blob-store-id' => $storeId,
            'x-api-blob-request-id' => $storeId . ':' . (int) (microtime(true) * 1000) . ':' . bin2hex(random_bytes(6)),
            'x-api-blob-request-attempt' => '0',
        ];
    }
}
