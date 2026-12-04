<?php

declare(strict_types=1);

namespace SesamePortal;

use RuntimeException;

final class FloorPlanTiles
{
    public const SIZE = 512;

    public static function buildMissing(): void
    {
        foreach (FloorPlans::all() as $plan) {
            if (!$plan['tiled']) self::build($plan['id']);
        }
    }

    public static function build(string $id, ?string $upload = null): void
    {
        $work = sys_get_temp_dir() . '/sesame-plan-' . bin2hex(random_bytes(12));
        if (!mkdir($work, 0700)) throw new RuntimeException('Cannot create tile workspace');
        try {
            if ($upload === null) {
                $upload = $work . '/source';
                $output = fopen($upload, 'xb');
                if (!$output) throw new RuntimeException('Cannot open floor plan source');
                try {
                    $parts = FloorPlans::imageParts($id);
                    while ($part = $parts->fetch()) {
                        $bytes = base64_decode($part['image_data'], true);
                        if ($bytes === false || fwrite($output, $bytes) !== strlen($bytes)) {
                            throw new RuntimeException('Cannot reconstruct floor plan source');
                        }
                    }
                } finally {
                    fclose($output);
                }
            }
            $proc = proc_open(['vips', '--vips-concurrency=2', 'dzsave', $upload, $work . '/plan',
                '--tile-size=' . self::SIZE, '--overlap=0', '--depth=onepixel', '--suffix=.webp[Q=85,effort=2,strip]'],
                [['file','/dev/null','r'], ['file','/dev/null','w'], ['file',$work . '/error','w']], $pipes);
            if (!is_resource($proc) || proc_close($proc) !== 0 || !is_file($work . '/plan_files/0/0_0.webp')) {
                throw new RuntimeException('Cannot generate floor plan tiles: ' . substr(trim((string)@file_get_contents($work . '/error')), 0, 400));
            }
            $db = DB::pdo();
            $db->beginTransaction();
            try {
                $db->prepare('DELETE FROM floor_plan_tiles WHERE plan_id=?')->execute([$id]);
                $insert = $db->prepare('INSERT INTO floor_plan_tiles(plan_id,tile_level,tile_x,tile_y,image_data) VALUES(?,?,?,?,?)');
                foreach (glob($work . '/plan_files/*/*.webp') as $path) {
                    [$x, $y] = explode('_', basename($path, '.webp'));
                    $bytes = file_get_contents($path);
                    if ($bytes === false || $bytes === '') throw new RuntimeException('Cannot read generated tile');
                    $insert->execute([$id, (int)basename(dirname($path)), (int)$x, (int)$y, base64_encode($bytes)]);
                }
                $db->commit();
            } catch (\Throwable $e) {
                $db->rollBack();
                throw $e;
            }
        } finally {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($work, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($files as $file) {
                if ($file->isDir()) rmdir($file->getPathname());
                else unlink($file->getPathname());
            }
            rmdir($work);
        }
    }
}
