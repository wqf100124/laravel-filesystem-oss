<?php

namespace I94m\LaravelFilesystemOss\Facades;

use Illuminate\Support\Facades\Facade;

class OssStorage extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'oss';
    }
}