<?php

namespace I94m\LaravelFilesystemOss;

use Illuminate\Support\ServiceProvider;

class OssStorageServiceProvider extends ServiceProvider
{
    public function register()
    {
        $this->app->register(OssServiceProvider::class);
    }
}