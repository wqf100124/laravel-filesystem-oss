<?php

namespace I94m\LaravelFilesystemOss;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ServiceProvider;
use League\Flysystem\Filesystem;
use AlibabaCloud\Oss\V2 AS Oss;

class OssServiceProvider extends ServiceProvider
{
    public function boot()
    {
        Storage::extend('oss', function (Application $app, array $config) {
            $credentialsProvider = new Oss\Credentials\StaticCredentialsProvider(
                $config['access_key_id'],
                $config['access_key_secret'],
                $config['security_token'] ?? null
            );

            $cfg = Oss\Config::loadDefault();
            $cfg->setCredentialsProvider(credentialsProvider: $credentialsProvider);

            $cfg->setRegion($config["region"]);

            if (isset($config["endpoint"])) {
                $cfg->setEndpoint($config["endpoint"]);
            }

            $adapter = new OssAdapter(new Oss\Client($cfg), $config);

            // 将配置传递给适配器
            $adapter->setConfig($config);

            return new FilesystemAdapter(
                new Filesystem($adapter, $config),
                $adapter,
                $config
            );
        });
    }
}