<?php

namespace App\Support;

class Asset
{
    /** asset() plus the file's change time, so browsers never keep an old copy. */
    public static function url(string $path): string
    {
        $file = public_path($path);

        return asset($path).(is_file($file) ? '?v='.filemtime($file) : '');
    }
}
