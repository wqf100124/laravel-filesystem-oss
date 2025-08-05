<?php

namespace I94m\LaravelFilesystemOss;

use Carbon\Carbon;
use Exception;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\Config;
use League\Flysystem\FileAttributes;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\UnableToCopyFile;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToWriteFile;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToRetrieveMetadata;
use AlibabaCloud\Oss\V2 as Oss;

class OssAdapter implements FilesystemAdapter
{
    protected Oss\Client $client;
    protected string     $bucket;
    protected string     $endpoint;
    protected string     $prefix;
    protected array      $config;

    public function __construct(Oss\Client $client, array $config = [])
    {
        $this->client   = $client;
        $this->bucket   = $config['bucket'];
        $this->endpoint = $config['endpoint'];
        $this->prefix   = trim($config['prefix'], '/');
        $this->config   = $config;
    }

    protected function applyPathPrefix(string $path): string
    {
        return $this->prefix !== ''
            ? $this->prefix . '/' . ltrim($path, '/')
            : $path;
    }

    /**
     * 检查目录是否存在
     */
    public function directoryExists(string $path): bool
    {
        $normalizedPath = rtrim($this->applyPathPrefix($path), '/') . '/';

        try {
            $request = new Oss\Models\ListObjectsRequest(
                bucket: $this->bucket,
                delimiter: '/',
                maxKeys: 1,
                prefix: $normalizedPath
            );

            $response = $this->client->listObjects($request);

            // 如果找到公共前缀或内容，则目录存在
            return !empty($response->body->commonPrefixes) || !empty($response->body->contents);
        } catch (Exception $e) {
            return false;
        }
    }

    /**
     * 检查文件是否存在
     */
    public function fileExists(string $path): bool
    {
        try {
            return $this->client->isObjectExist(
                bucket: $this->bucket,
                key: $this->applyPathPrefix($path)
            );
        } catch (Exception $e) {
            return false;
        }
    }

    public function write(string $path, string $contents, Config $config): void
    {
        try {
            // 创建上传对象的请求对象
            $request = new Oss\Models\PutObjectRequest(
                bucket: $this->bucket,
                key: $this->applyPathPrefix($path),
                body: Oss\Utils::streamFor($contents)
            );

            $this->client->putObject($request);
        } catch (Exception $e) {
            throw UnableToWriteFile::atLocation($path, $e->getMessage());
        }
    }

    public function writeStream(string $path, $contents, Config $config): void
    {
        try {
            $request = new Oss\Models\PutObjectRequest(
                bucket: $this->bucket,
                key: $this->applyPathPrefix($path),
                contentType: $config->get('mimetype'),
                body: Oss\Utils::streamFor($contents)
            );

            $this->client->putObject($request);
        } catch (Exception $e) {
            throw UnableToWriteFile::atLocation($path, $e->getMessage());
        }
    }

    public function read(string $path): string
    {
        try {
            $request = new Oss\Models\GetObjectRequest(
                bucket: $this->bucket,
                key: $this->applyPathPrefix($path),
            );

            $response = $this->client->getObject($request);
            return (string)$response->body;
        } catch (Exception $e) {
            throw UnableToReadFile::fromLocation($path, $e->getMessage());
        }
    }

    public function readStream(string $path)
    {
        try {
            $request = new Oss\Models\GetObjectRequest(
                bucket: $this->bucket,
                key: $this->applyPathPrefix($path)
            );

            $response = $this->client->getObject($request);

            $temp = fopen('php://temp', 'w+');
            fwrite($temp, (string)$response->body);
            rewind($temp);
            return $temp;
        } catch (Exception $e) {
            throw UnableToReadFile::fromLocation($path, $e->getMessage());
        }
    }

    /**
     * 删除文件
     */
    public function delete(string $path): void
    {
        try {
            $request = new Oss\Models\DeleteObjectRequest(
                $this->bucket,
                $this->applyPathPrefix($path)
            );

            $this->client->deleteObject($request);
        } catch (Exception $e) {
            throw UnableToDeleteFile::atLocation($path, $e->getMessage());
        }
    }

    public function deleteDirectory(string $path): void
    {
        $path = rtrim($this->applyPathPrefix($path), '/') . '/';

        try {
            // 使用分页器列出目录下的所有对象
            $paginator = new Oss\Paginator\ListObjectsV2Paginator(client: $this->client);
            $iter      = $paginator->iterPage(new Oss\Models\ListObjectsV2Request(
                bucket: $this->bucket,
                prefix: $path
            ));

            // 收集所有要删除的对象
            $objectsToDelete = [];
            foreach ($iter as $result) {
                if (!empty($result->body->contents)) {
                    foreach ($result->body->contents as $content) {
                        $objectsToDelete[] = ['key' => $content->key];
                    }
                }
            }

            // 批量删除对象
            if (!empty($objectsToDelete)) {
                $deleteRequest = new Oss\Models\DeleteMultipleObjectsRequest(
                    bucket: $this->bucket,
                    objects: $objectsToDelete,
                );

                $this->client->deleteMultipleObjects($deleteRequest);
            }
        } catch (Exception $e) {
            throw UnableToDeleteFile::atLocation($path, $e->getMessage());
        }
    }

    public function createDirectory(string $path, Config $config): void
    {
        try {
            $request = new Oss\Models\PutObjectRequest(
                bucket: $this->bucket,
                key: rtrim($this->applyPathPrefix($path), '/') . '/',
                body: ''
            );

            $this->client->putObject($request);
        } catch (Exception $e) {
            // 目录创建失败，忽略或记录日志
        }
    }

    public function setVisibility(string $path, string $visibility): void
    {
        try {
            $acl = $visibility === 'public' ? 'public-read' : 'private';

            $request = new Oss\Models\PutObjectAclRequest(
                bucket: $this->bucket,
                key: $this->applyPathPrefix($path),
                acl: $acl
            );

            $this->client->putObjectAcl($request);
        } catch (Exception $e) {
            throw UnableToRetrieveMetadata::visibility($path, $e->getMessage());
        }
    }

    public function visibility(string $path): FileAttributes
    {
        try {
            $request = new Oss\Models\GetObjectAclRequest(
                bucket: $this->bucket,
                key: $this->applyPathPrefix($path),
            );

            $response = $this->client->getObjectAcl($request);

            $visibility = $response->body->acl === 'private' ? 'private' : 'public';

            return new FileAttributes($path, null, $visibility);
        } catch (Exception $e) {
            throw UnableToRetrieveMetadata::visibility($path, $e->getMessage());
        }
    }

    public function mimeType(string $path): FileAttributes
    {
        return $this->getMetadata($path, 'mimetype');
    }

    public function lastModified(string $path): FileAttributes
    {
        return $this->getMetadata($path, 'lastModified');
    }

    public function fileSize(string $path): FileAttributes
    {
        return $this->getMetadata($path, 'fileSize');
    }

    protected function getMetadata(string $path, string $type): FileAttributes
    {
        try {
            // 创建HeadObjectRequest对象，用于获取对象的元数据信息
            $request = new Oss\Models\HeadObjectRequest(
                $this->bucket,
                $this->applyPathPrefix($path)
            );

            // 执行获取对象元数据的操作
            $result = $this->client->headObject($request);

            $headers    = $result->headers;
            $attributes = [
                'fileSize'     => $headers['content-length'][0] ?? 0,
                'lastModified' => isset($headers['last-modified'])
                    ? strtotime($headers['last-modified'][0])
                    : 0,
                'mimetype'     => $headers['content-type'][0] ?? 'application/octet-stream'
            ];

            return new FileAttributes(
                $path,
                $attributes['fileSize'],
                null,
                $attributes['lastModified'],
                $attributes['mimetype']
            );
        } catch (Exception $e) {
            throw UnableToRetrieveMetadata::create($path, $type, $e->getMessage());
        }
    }

    public function listContents(string $path, bool $deep): iterable
    {
        $path = rtrim($this->applyPathPrefix($path), '/') . '/';

        // 如果是根路径，避免添加多余的 "/"
        if ($path === '/') {
            $path = '';
        }

        // 创建Paginator对象，用于分页列出Bucket中的对象
        $paginator = new Oss\Paginator\ListObjectsV2Paginator(client: $this->client);

        // 初始化分页迭代器
        $iter = $paginator->iterPage(new Oss\Models\ListObjectsV2Request(
            bucket: $this->bucket,
            delimiter: $deep ? '' : '/',
            startAfter: $path,
            prefix: $path
        ));

        // 遍历所有分页结果
        foreach ($iter as $result) {
            // 处理文件
            if (!empty($result->body->contents)) {
                foreach ($result->body->contents as $content) {
                    $key = $content->key;

                    // 跳过目录标记本身
                    if ($key === $path) {
                        continue;
                    }

                    yield new FileAttributes(
                        $this->removePathPrefix($key),
                        $content->size,
                        null,
                        strtotime($content->lastModified),
                        $content->type
                    );
                }
            }

            // 处理目录
            if (!empty($result->body->commonPrefixes)) {
                foreach ($result->body->commonPrefixes as $prefix) {
                    yield new DirectoryAttributes(
                        $this->removePathPrefix(rtrim($prefix->prefix, '/'))
                    );
                }
            }
        }
    }

    protected function removePathPrefix(string $path): string
    {
        return $this->prefix !== ''
            ? substr($path, strlen($this->prefix) + 1)
            : $path;
    }

    public function move(string $source, string $destination, Config $config): void
    {
        try {
            $this->copy($source, $destination, $config);
            $this->delete($source);
        } catch (Exception $e) {
            throw UnableToCopyFile::fromLocationTo($source, $destination, $e->getMessage());
        }
    }

    public function copy(string $source, string $destination, Config $config): void
    {
        try {
            $request = new Oss\Models\CopyObjectRequest([
                'bucket'    => $this->bucket,
                'key'       => $this->applyPathPrefix($destination),
                'sourceKey' => $this->applyPathPrefix($source)
            ]);

            $this->client->copyObject($request);
        } catch (Exception $e) {
            throw UnableToCopyFile::fromLocationTo($source, $destination, $e);
        }
    }

    public function getUrl(string $path, array $options = []): string
    {
        $key = ltrim($this->applyPathPrefix($path), '/');

        // 自定义域名处理
        if (!empty($this->config['url'])) {
            $baseUrl = rtrim($this->config['url'], '/');
            return "{$baseUrl}/{$key}";
        }

        // 默认OSS域名处理
        $region = $this->config['region'] ?? 'oss-cn-hangzhou';
        $bucket = $this->config['bucket'];
        $domain = "{$bucket}.{$region}.aliyuncs.com";

        return $this->generateUrl($domain, $key, $options);
    }

    protected function generateUrl(string $domain, string $key, array $options): string
    {
        $signed = $options['signed'] ?? false;

        if ($signed) {
            return $this->getSignedUrl($key, $options);
        }

        return "https://{$domain}/{$key}";
    }

    /**
     * 生成预签名URL
     */
    protected function getSignedUrl(string $key, array $options): string
    {
        try {
            $expires = $options['expires'] ?? 3600; // 默认1小时

            // 直接使用客户端的presign方法（如果存在）
            if (method_exists($this->client, 'presign')) {
                $request = new Oss\Models\GetObjectRequest(
                    bucket: $this->bucket,
                    key: $this->applyPathPrefix($key),
                );

                $presignedRequest = $this->client->presign($request, [
                    'expiration' => new \DateTimeImmutable("+{$expires} seconds")
                ]);

                return (string)$presignedRequest->getUrl();
            }

            // 如果没有presign方法，尝试使用其他可能的方法
            // 或者直接构造带签名参数的URL（需要实现签名算法）
            $region = $this->config['region'] ?? 'oss-cn-hangzhou';
            $bucket = $this->config['bucket'];
            $domain = "{$bucket}.{$region}.aliyuncs.com";
            return "https://{$domain}/{$key}";
        } catch (Exception $e) {
            // 如果生成失败，构造一个基本的URL
            $region = $this->config['region'] ?? 'oss-cn-hangzhou';
            $bucket = $this->config['bucket'];
            $domain = "{$bucket}.{$region}.aliyuncs.com";
            return "https://{$domain}/{$key}";
        }
    }

    /**
     * 获取临时密钥
     *
     * @param array $options
     * @return array
     */
    public function sts(array $options = []): array
    {
        $maxFileSize   = (int)($options['max_file_size'] ?? 1024 * 1024 * 1024);
        $expireSeconds = (int)($options['expire'] ?? 30 * 60);
        $prefix        = $options['prefix'] ?? '';

        if ($this->config['prefix']) {
            $prefix = $this->config['prefix'] . '/' . $prefix;
        }

        // 有效期
        $expiration = Carbon::now()->utc()->addSeconds($expireSeconds)->format('Y-m-d\TH:i:s.000\Z');
        $now        = Carbon::now()->utc();
        $ossDate    = $now->format('Ymd\THis\Z');

        $credential = "{$this->config['access_key_id']}/{$now->format('Ymd')}/{$this->config['region']}/oss/aliyun_v4_request";

        $policy = [
            "expiration" => $expiration,
            "conditions" => [
                ["bucket" => $this->config['bucket']],
                ["eq", '$success_action_status', strval($options['success_action_status'] ?? 201)],
                ["content-length-range", 1, $maxFileSize],
                ["starts-with", '$key', $prefix],
                ["in", '$content-type', $options['mime_types'] ?? ['*']],
                ["x-oss-signature-version" => "OSS4-HMAC-SHA256"],
                ["x-oss-credential" => $credential],
                ["x-oss-date" => $ossDate],
            ]
        ];

        $policyBase64 = base64_encode(json_encode($policy, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $dateKey              = hash_hmac('sha256', $now->format('Ymd'), 'aliyun_v4' . $this->config['access_key_secret'], true);
        $dateRegionKey        = hash_hmac('sha256', $this->config['region'], $dateKey, true);
        $dateRegionServiceKey = hash_hmac('sha256', 'oss', $dateRegionKey, true);
        $signingKey           = hash_hmac('sha256', 'aliyun_v4_request', $dateRegionServiceKey, true);

        $signature = hash_hmac('sha256', $policyBase64, $signingKey);

        return [
            'url'     => $this->config['url'] ?? '',
            'payload' => [
                'policy'                  => $policyBase64,
                'x-oss-signature-version' => "OSS4-HMAC-SHA256",
                'x-oss-credential'        => $credential,
                'x-oss-date'              => $ossDate,
                'x-oss-signature'         => $signature,
                'success_action_status'   => strval($options['success_action_status'] ?? 201),
            ]
        ];
    }

    public function getConfig(): array
    {
        return $this->config;
    }

    public function setConfig(array $config): self
    {
        $this->config = $config;
        return $this;
    }
}
