<?php

declare(strict_types=1);

namespace SesamePortal;

use InvalidArgumentException;

final class FloorPlans
{
    public const MAX_MIB = 24;
    public const MAX_MEGAPIXELS = 200;
    // Each encoded part fits in a single database packet, including on MySQL.
    private const PART_BYTES = 384 * 1024;
    private const COLUMNS = 'id, name, width, height, min_zoom, anchors, mime,
        CASE WHEN EXISTS (SELECT 1 FROM floor_plan_tiles t WHERE t.plan_id=floor_plans.id
        AND tile_level=0 AND tile_x=0 AND tile_y=0) THEN 1 ELSE 0 END AS tiled';

    public static function migrate(): void
    {
        $text = DB::driver() === 'mysql' ? 'MEDIUMTEXT' : 'TEXT';
        DB::pdo()->exec("CREATE TABLE IF NOT EXISTS floor_plans (
            id CHAR(24) PRIMARY KEY, name VARCHAR(160) NOT NULL,
            width INTEGER NOT NULL, height INTEGER NOT NULL, min_zoom INTEGER NOT NULL,
            anchors TEXT NULL, mime VARCHAR(16) NOT NULL, image_data {$text} NOT NULL
        )");
        DB::pdo()->exec("CREATE TABLE IF NOT EXISTS floor_plan_image_parts (
            plan_id CHAR(24) NOT NULL, part_no INTEGER NOT NULL, image_data {$text} NOT NULL,
            PRIMARY KEY (plan_id, part_no),
            FOREIGN KEY (plan_id) REFERENCES floor_plans(id) ON DELETE CASCADE
        )");
        DB::pdo()->exec("CREATE TABLE IF NOT EXISTS floor_plan_tiles (
            plan_id CHAR(24) NOT NULL, tile_level INTEGER NOT NULL, tile_x INTEGER NOT NULL, tile_y INTEGER NOT NULL,
            image_data {$text} NOT NULL, PRIMARY KEY (plan_id, tile_level, tile_x, tile_y),
            FOREIGN KEY (plan_id) REFERENCES floor_plans(id) ON DELETE CASCADE
        )");
        DB::pdo()->exec('CREATE TABLE IF NOT EXISTS floor_plan_cameras (
            camera_id BIGINT PRIMARY KEY,
            plan_id CHAR(24) NOT NULL,
            FOREIGN KEY (camera_id) REFERENCES cameras(id) ON DELETE CASCADE,
            FOREIGN KEY (plan_id) REFERENCES floor_plans(id) ON DELETE CASCADE
        )');
    }

    private static function metadata(array $row): array
    {
        $row['width'] = (int)$row['width'];
        $row['height'] = (int)$row['height'];
        $row['min_zoom'] = (int)$row['min_zoom'];
        $row['tiled'] = (bool)$row['tiled'];
        $row['anchors'] = $row['anchors'] === null ? null : json_decode($row['anchors'], true, 8, JSON_THROW_ON_ERROR);
        return $row;
    }

    public static function all(): array
    {
        return array_map([self::class, 'metadata'], DB::pdo()->query('SELECT ' . self::COLUMNS . ' FROM floor_plans ORDER BY name,id')->fetchAll());
    }

    public static function find(string $id): ?array
    {
        $stmt = DB::pdo()->prepare('SELECT ' . self::COLUMNS . ' FROM floor_plans WHERE id=?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ? self::metadata($row) : null;
    }

    public static function name(mixed $value): string
    {
        $name = trim((string)$value);
        if ($name === '' || !preg_match('/^.{1,160}$/usD', $name)) {
            throw new InvalidArgumentException('name');
        }
        return $name;
    }

    public static function number(mixed $value, float $min, float $max): float
    {
        if (!is_numeric($value)) {
            throw new InvalidArgumentException('point');
        }
        $value = (float)$value;
        if (!is_finite($value) || $value < $min || $value > $max) {
            throw new InvalidArgumentException('point');
        }
        return $value;
    }

    public static function zoom(mixed $value): int
    {
        $zoom = filter_var($value, FILTER_VALIDATE_INT);
        if ($zoom === false || $zoom < 0 || $zoom > 24) {
            throw new InvalidArgumentException('zoom');
        }
        return $zoom;
    }

    public static function upload(string $name, int $zoom, array $file): string
    {
        $tmp = $file['tmp_name'] ?? '';
        if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_uploaded_file($tmp) || filesize($tmp) > self::MAX_MIB * 1024 * 1024) {
            throw new InvalidArgumentException('image');
        }
        $info = @getimagesize($tmp);
        if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true) ||
            $info[0] < 2 || $info[1] < 2 || $info[0] * $info[1] > self::MAX_MEGAPIXELS * 1000000) {
            throw new InvalidArgumentException('image');
        }
        $id = bin2hex(random_bytes(12));
        $source = fopen($tmp, 'rb');
        if ($source === false) {
            throw new InvalidArgumentException('image');
        }
        $pdo = DB::pdo();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('INSERT INTO floor_plans(id,name,width,height,min_zoom,mime,image_data) VALUES(?,?,?,?,?,?,?)')
                ->execute([$id, $name, $info[0], $info[1], $zoom, $info['mime'], '']);
            $insert = $pdo->prepare('INSERT INTO floor_plan_image_parts(plan_id,part_no,image_data) VALUES(?,?,?)');
            $part = 0;
            while (!feof($source)) {
                $bytes = fread($source, self::PART_BYTES);
                if ($bytes === false || ($bytes === '' && !feof($source))) {
                    throw new InvalidArgumentException('image');
                }
                if ($bytes !== '') {
                    $insert->execute([$id, $part++, base64_encode($bytes)]);
                }
            }
            $pdo->commit();
        } catch (\Throwable $error) {
            $pdo->rollBack();
            throw $error;
        } finally {
            fclose($source);
        }
        try {
            FloorPlanTiles::build($id, $tmp);
        } catch (\Throwable $error) {
            // Keep the accepted original usable if this host lacks the image processor.
            error_log('Floor plan ' . $id . ': ' . $error->getMessage());
        }
        return $id;
    }

    public static function imageParts(string $id, bool $metadataOnly = false): \PDOStatement
    {
        $stmt = DB::pdo()->prepare($metadataOnly ? 'SELECT mime FROM floor_plans WHERE id=?' :
            'SELECT p.mime, COALESCE(i.image_data, p.image_data) AS image_data
             FROM floor_plans p LEFT JOIN floor_plan_image_parts i ON i.plan_id=p.id
             WHERE p.id=? ORDER BY i.part_no');
        $stmt->execute([$id]);
        return $stmt;
    }

    public static function calibrate(array $plan, array $input): void
    {
        $points = [];
        foreach (['a','b'] as $point) {
            $points[] = [
                'x' => self::number($input[$point . '_x'] ?? null, 0, $plan['width']),
                'y' => self::number($input[$point . '_y'] ?? null, 0, $plan['height']),
                'lat' => self::number($input[$point . '_lat'] ?? null, -85.051128, 85.051128),
                'lng' => self::number($input[$point . '_lng'] ?? null, -180, 180),
            ];
        }
        [$a, $b] = $points;
        $lngDelta = min(abs($a['lng'] - $b['lng']), 360 - abs($a['lng'] - $b['lng']));
        if (hypot($a['x'] - $b['x'], $a['y'] - $b['y']) < 1 ||
            hypot($a['lat'] - $b['lat'], $lngDelta * cos(deg2rad($a['lat']))) < 0.000001) {
            throw new InvalidArgumentException('separation');
        }
        DB::pdo()->prepare('UPDATE floor_plans SET name=?, min_zoom=?, anchors=? WHERE id=?')
            ->execute([self::name($input['name'] ?? ''), self::zoom($input['min_zoom'] ?? null), json_encode($points, JSON_THROW_ON_ERROR), $plan['id']]);
    }

    public static function forCamera(int $camera): ?array
    {
        $stmt = DB::pdo()->prepare('SELECT p.id,p.name FROM floor_plan_cameras fp JOIN floor_plans p ON p.id=fp.plan_id WHERE fp.camera_id=?');
        $stmt->execute([$camera]);
        return $stmt->fetch() ?: null;
    }

    // A similarity transform in Web Mercator, with image Y increasing downwards.
    public static function geographicPoint(array $anchors, float $x, float $y): array
    {
        [$a, $b] = $anchors;
        $dx = $b['x'] - $a['x'];
        $dy = $b['y'] - $a['y'];
        $lengthSquared = $dx * $dx + $dy * $dy;
        $mercatorY = static fn ($lat) => -asinh(tan(deg2rad($lat)));
        $u = deg2rad(fmod($b['lng'] - $a['lng'] + 540, 360) - 180);
        $v = $mercatorY($b['lat']) - $mercatorY($a['lat']);
        $scaleCos = ($u * $dx + $v * $dy) / $lengthSquared;
        $scaleSin = ($v * $dx - $u * $dy) / $lengthSquared;
        $lng = $a['lng'] + rad2deg($scaleCos * ($x - $a['x']) - $scaleSin * ($y - $a['y']));
        $my = $mercatorY($a['lat']) + $scaleSin * ($x - $a['x']) + $scaleCos * ($y - $a['y']);
        $lat = rad2deg(atan(sinh(-$my)));
        $lng = fmod(fmod($lng + 180, 360) + 360, 360) - 180;
        if (abs($lat) > 85.051128) throw new InvalidArgumentException('point');
        return [$lat, $lng];
    }

    public static function place(array $plan, int $camera, mixed $x, mixed $y, string $revision, mixed $direction = null, mixed $viewAngle = null): void
    {
        if (!$plan['anchors']) {
            throw new InvalidArgumentException('calibration');
        }
        $move = ($x !== null && $x !== '') || ($y !== null && $y !== '');
        if ($move) {
            $x = self::number($x, 0, $plan['width']);
            $y = self::number($y, 0, $plan['height']);
        }
        $changes = [];
        foreach (['direction_deg' => [$direction, 0, 359], 'view_angle_deg' => [$viewAngle, 1, 180]] as $column => [$value, $min, $max]) {
            if ($value === null) continue;
            $value = filter_var($value, FILTER_VALIDATE_INT);
            if ($value === false || $value < $min || $value > $max) throw new InvalidArgumentException($column);
            $changes[$column] = $value;
        }
        if (!$move && !$changes) throw new InvalidArgumentException('point');
        $upsert = DB::driver() === 'mysql'
            ? 'ON DUPLICATE KEY UPDATE plan_id=VALUES(plan_id)'
            : 'ON CONFLICT(camera_id) DO UPDATE SET plan_id=excluded.plan_id';
        $pdo = DB::pdo();
        $pdo->beginTransaction();
        try {
            $lock = DB::driver() === 'sqlite' ? '' : ' FOR UPDATE';
            $stmt = $pdo->prepare('SELECT anchors FROM floor_plans WHERE id=?' . $lock);
            $stmt->execute([$plan['id']]);
            $anchors = $stmt->fetchColumn();
            if (!$anchors) throw new InvalidArgumentException('calibration');
            $points = json_decode($anchors, true, 8, JSON_THROW_ON_ERROR);
            if (!hash_equals(self::revision($points), $revision)) throw new InvalidArgumentException('revision');
            $stmt = $pdo->prepare('SELECT latitude,longitude FROM cameras WHERE id=?' . $lock);
            $stmt->execute([$camera]);
            $row = $stmt->fetch();
            if (!$row) throw new InvalidArgumentException('camera');
            if ($move) {
                [$changes['latitude'], $changes['longitude']] = self::geographicPoint($points, $x, $y);
                $pdo->prepare('INSERT INTO floor_plan_cameras(camera_id,plan_id) VALUES(?,?) ' . $upsert)->execute([$camera, $plan['id']]);
            } else {
                $stmt = $pdo->prepare('SELECT plan_id FROM floor_plan_cameras WHERE camera_id=?' . $lock);
                $stmt->execute([$camera]);
                if ($stmt->fetchColumn() !== $plan['id'] || $row['latitude'] === null || $row['longitude'] === null) {
                    throw new InvalidArgumentException('point');
                }
            }
            $set = implode('=?, ', array_keys($changes)) . '=?';
            $pdo->prepare('UPDATE cameras SET ' . $set . ' WHERE id=?')->execute([...array_values($changes), $camera]);
            $pdo->commit();
        } catch (\Throwable $error) {
            $pdo->rollBack();
            throw $error;
        }
    }

    public static function revision(array $anchors): string
    {
        return hash('sha256', json_encode($anchors, JSON_THROW_ON_ERROR));
    }
}
