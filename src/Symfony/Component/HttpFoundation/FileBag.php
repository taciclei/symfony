<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation;

use Symfony\Component\HttpFoundation\File\UploadedFile;

use function symfony_rust_empty_uploads as emptyUploads;

/**
 * FileBag is a container for uploaded files.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 * @author Bulat Shakirzyanov <mallluhuct@gmail.com>
 */
class FileBag extends ParameterBag
{
    private const FILE_KEYS = ['error', 'full_path', 'name', 'size', 'tmp_name', 'type'];

    /**
     * @param array|UploadedFile[] $parameters An array of HTTP files
     */
    public function __construct(array $parameters = [])
    {
        if (self::class === $this::class && !isset($this->parameters)) {
            if (!$parameters) {
                $this->parameters = [];

                return;
            }

            if (\extension_loaded('symfony_rust') && \function_exists('symfony_rust_empty_uploads')
                && null !== $empty = emptyUploads($parameters)) {
                $this->parameters = $empty;

                return;
            }
        }

        $this->replace($parameters);
    }

    public function replace(array $files = []): void
    {
        if (\extension_loaded('symfony_rust')) {
            symfony_rust_input_replace($this, $files, fn () => $this->parameters = []);

            return;
        }

        $this->parameters = [];
        $this->add($files);
    }

    public function set(string $key, mixed $value): void
    {
        if (\extension_loaded('symfony_rust')) {
            symfony_rust_file_set($this, $key, $value, [
                'invalid' => static fn () => throw new \InvalidArgumentException('An uploaded file must be an array or an instance of UploadedFile.'),
                'assign' => parent::set(...),
            ]);

            return;
        }

        if (!\is_array($value) && !$value instanceof UploadedFile) {
            throw new \InvalidArgumentException('An uploaded file must be an array or an instance of UploadedFile.');
        }

        parent::set($key, $this->convertFileInformation($value));
    }

    public function add(array $files = []): void
    {
        if (\extension_loaded('symfony_rust')) {
            symfony_rust_input_add($this, $files);

            return;
        }

        foreach ($files as $key => $file) {
            $this->set($key, $file);
        }
    }

    /**
     * Converts uploaded files to UploadedFile instances.
     *
     * @return UploadedFile[]|UploadedFile|null
     */
    protected function convertFileInformation(array|UploadedFile $file): array|UploadedFile|null
    {
        if (\extension_loaded('symfony_rust')) {
            return symfony_rust_file_convert($this, $file, [
                'keys' => static fn ($file) => array_keys($file + ['full_path' => null]),
                'create' => static fn ($file) => new UploadedFile($file['tmp_name'], $file['full_path'] ?? $file['name'], $file['type'], $file['error'], false),
            ]);
        }

        if ($file instanceof UploadedFile) {
            return $file;
        }

        $file = $this->fixPhpFilesArray($file);
        $keys = array_keys($file + ['full_path' => null]);
        sort($keys);

        if (self::FILE_KEYS === $keys) {
            if (\UPLOAD_ERR_NO_FILE === $file['error']) {
                $file = null;
            } else {
                $file = new UploadedFile($file['tmp_name'], $file['full_path'] ?? $file['name'], $file['type'], $file['error'], false);
            }
        } else {
            $file = array_map(fn ($v) => $v instanceof UploadedFile || \is_array($v) ? $this->convertFileInformation($v) : $v, $file);
            if (array_is_list($file)) {
                $file = array_filter($file);
            }
        }

        return $file;
    }

    /**
     * Fixes a malformed PHP $_FILES array.
     *
     * PHP has a bug that the format of the $_FILES array differs, depending on
     * whether the uploaded file fields had normal field names or array-like
     * field names ("normal" vs. "parent[child]").
     *
     * This method fixes the array to look like the "normal" $_FILES array.
     *
     * It's safe to pass an already converted array, in which case this method
     * just returns the original array unmodified.
     */
    protected function fixPhpFilesArray(array $data): array
    {
        if (\extension_loaded('symfony_rust')) {
            return symfony_rust_file_fix($this, $data, [
                'keys' => static fn ($data) => array_keys($data + ['full_path' => null]),
                'isset_name' => static fn () => isset($data['name']),
                'names' => static fn () => $data['name'],
                'row' => static fn ($key, $name) => [
                    'error' => $data['error'][$key],
                    'name' => $name,
                    'type' => $data['type'][$key],
                    'tmp_name' => $data['tmp_name'][$key],
                    'size' => $data['size'][$key],
                ],
                'has_path' => static fn ($key) => isset($data['full_path'][$key]),
                'path' => static fn ($key) => $data['full_path'][$key],
            ]);
        }

        $keys = array_keys($data + ['full_path' => null]);
        sort($keys);

        if (self::FILE_KEYS !== $keys || !isset($data['name']) || !\is_array($data['name'])) {
            return $data;
        }

        $files = $data;
        foreach (self::FILE_KEYS as $k) {
            unset($files[$k]);
        }

        foreach ($data['name'] as $key => $name) {
            $files[$key] = $this->fixPhpFilesArray([
                'error' => $data['error'][$key],
                'name' => $name,
                'type' => $data['type'][$key],
                'tmp_name' => $data['tmp_name'][$key],
                'size' => $data['size'][$key],
            ] + (isset($data['full_path'][$key]) ? [
                'full_path' => $data['full_path'][$key],
            ] : []));
        }

        return $files;
    }
}
