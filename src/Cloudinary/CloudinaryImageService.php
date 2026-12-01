<?php

namespace Franciscovillaquiran\LaravelRelationGenerator\Cloudinary;

use Cloudinary\Cloudinary;
use Illuminate\Http\UploadedFile;
use RuntimeException;

class CloudinaryImageService
{
    public function upload(UploadedFile $file): string
    {
        if (!$file->isValid()) {
            throw new RuntimeException('The uploaded image could not be read.');
        }
        $path = $file->getRealPath();
        if (!is_string($path) || $path === '') {
            throw new RuntimeException('The uploaded image has no readable temporary path.');
        }

        $cloudinary = new Cloudinary([
            'cloud' => [
                'cloud_name' => config('cloudinary.cloud_name'),
                'api_key' => config('cloudinary.api_key'),
                'api_secret' => config('cloudinary.api_secret'),
            ],
            'url' => ['secure' => true],
        ]);
        $response = $cloudinary->uploadApi()->upload($path);
        $url = $response['secure_url'] ?? null;
        if (!is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false
            || parse_url($url, PHP_URL_SCHEME) !== 'https') {
            throw new RuntimeException('Cloudinary did not return a valid HTTPS image URL.');
        }

        return $url;
    }
}
