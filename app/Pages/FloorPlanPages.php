<?php

declare(strict_types=1);

namespace SesamePortal;

use InvalidArgumentException;

trait FloorPlanPages
{
    private static function fpText(string $ru, string $en): string
    {
        return I18n::locale() === 'ru' ? $ru : $en;
    }

    private static function floorPlanData(array $plans): void
    {
        echo '<script id="fp-data" type="application/json">' . json_encode($plans, JSON_HEX_TAG | JSON_THROW_ON_ERROR) . '</script>';
    }

    private static function floorPlanImage(): void
    {
        $user = Auth::requireLogin();
        $id = (string)($_GET['id'] ?? '');
        if (!Repo::floorPlanAllowed($user, $id)) {
            http_response_code(404);
            return;
        }
        $etag = '"' . $id . '"';
        $cached = ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag;
        // Earlier plans have one inline image. New uploads use ordered parts.
        $stmt = FloorPlans::imageParts($id, $cached);
        $row = $stmt->fetch();
        if (!$row) {
            http_response_code(404);
            return;
        }
        header('Content-Type: ' . $row['mime']);
        header('Cache-Control: private, no-cache');
        header('ETag: ' . $etag);
        header('X-Content-Type-Options: nosniff');
        session_write_close();
        if ($cached) {
            http_response_code(304);
            return;
        }
        do {
            echo base64_decode($row['image_data']);
        } while ($row = $stmt->fetch());
    }

    private static function floorPlanTile(): void
    {
        $user = Auth::requireLogin();
        session_write_close();
        $id = (string)($_GET['id'] ?? '');
        $params = [$id];
        foreach (['level', 'x', 'y'] as $key) {
            $n = filter_var($_GET[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100000000]]);
            if ($n === false) { http_response_code(404); return; }
            $params[] = $n;
        }
        if (!preg_match('/^[a-f0-9]{24}$/D', $id) || !Repo::floorPlanAllowed($user, $id)) {
            http_response_code(404);
            return;
        }
        $etag = '"' . implode('-', $params) . '"';
        $cached = ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag;
        $stmt = DB::pdo()->prepare('SELECT ' . ($cached ? '1' : 'image_data') . ' FROM floor_plan_tiles WHERE plan_id=? AND tile_level=? AND tile_x=? AND tile_y=?');
        $stmt->execute($params);
        $data = $stmt->fetchColumn();
        if ($data === false) { http_response_code(404); return; }
        header('Cache-Control: private, no-cache');
        header('ETag: ' . $etag);
        if ($cached) { http_response_code(304); return; }
        $bytes = base64_decode($data);
        header('Content-Type: image/webp');
        header('Content-Length: ' . strlen($bytes));
        header('X-Content-Type-Options: nosniff');
        echo $bytes;
    }

    private static function floorPlanSettings(): void
    {
        Auth::requireAdmin();
        $id = (string)($_GET['id'] ?? '');
        $plan = $id !== '' ? FloorPlans::find($id) : null;
        if ($id !== '' && !$plan) {
            http_response_code(404);
            return;
        }
        $limits = sprintf(self::fpText('PNG или JPEG до %d МиБ и %d Мп', 'PNG or JPEG up to %d MiB and %d MP'), FloorPlans::MAX_MIB, FloorPlans::MAX_MEGAPIXELS);
        $error = '';
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            try {
                $action = $_POST['action'] ?? '';
                if ($action === 'upload') {
                    $id = FloorPlans::upload(FloorPlans::name($_POST['name'] ?? ''), FloorPlans::zoom($_POST['min_zoom'] ?? null), $_FILES['image'] ?? []);
                } elseif (!$plan) {
                    throw new InvalidArgumentException('plan');
                } elseif ($action === 'calibrate') {
                    FloorPlans::calibrate($plan, $_POST);
                } elseif ($action === 'place') {
                    $camera = (int)($_POST['camera'] ?? 0);
                    FloorPlans::place($plan, $camera, $_POST['x'] ?? null, $_POST['y'] ?? null,
                        (string)($_POST['revision'] ?? ''), $_POST['direction_deg'] ?? null, $_POST['view_angle_deg'] ?? null);
                    Util::redirect('/admin/floor-plans?id=' . rawurlencode($id) . '&camera=' . $camera . '#fp-placement');
                } elseif ($action === 'unplace') {
                    DB::pdo()->prepare('DELETE FROM floor_plan_cameras WHERE plan_id=? AND camera_id=?')->execute([$id, (int)($_POST['camera'] ?? 0)]);
                } elseif ($action === 'delete' && ($_POST['confirmed'] ?? '') === '1') {
                    DB::pdo()->prepare('DELETE FROM floor_plans WHERE id=?')->execute([$id]);
                    $id = '';
                } else {
                    throw new InvalidArgumentException('plan');
                }
                Util::redirect('/admin/floor-plans' . ($id === '' ? '' : '?id=' . rawurlencode($id)) . ($action === 'unplace' ? '#fp-placement' : ''));
            } catch (InvalidArgumentException $e) {
                http_response_code(422);
                $error = match ($e->getMessage()) {
                    'image' => $limits,
                    'revision' => self::fpText('Привязка изменилась. Укажите точку ещё раз.', 'Alignment has changed. Select the position again.'),
                    'direction_deg' => self::fpText('Введите направление от 0 до 359°.', 'Enter a direction from 0 to 359°.'),
                    'view_angle_deg' => self::fpText('Введите угол обзора от 1 до 180°.', 'Enter a field of view from 1 to 180°.'),
                    'zoom' => self::fpText('Масштаб должен быть от 0 до 24.', 'Choose a zoom level from 0 to 24.'),
                    'name' => self::fpText('Введите название до 160 символов.', 'Enter a name of up to 160 characters.'),
                    'separation' => self::fpText('Выберите две разные точки на плане и на карте.', 'Choose two distinct points on both the plan and the map.'),
                    default => self::fpText('Проверьте выбранную камеру и координаты точек.', 'Check the selected camera and point coordinates.'),
                };
            }
        }
        self::layout(self::fpText('Планы помещений', 'Floor plans'), function () use ($plan, $error, $limits) {
            self::notice($error, 'danger');
            echo '<div class="fp-toolbar"><a href="/viewer/map">' . self::fpText('Карта камер', 'Camera map') . '</a>';
            foreach (FloorPlans::all() as $item) {
                echo '<a class="btn" href="/admin/floor-plans?id=' . Util::h($item['id']) . '">' . Util::h($item['name']) . '</a>';
            }
            if ($plan) echo '<a href="/admin/floor-plans">' . self::fpText('Добавить план', 'Add plan') . '</a>';
            echo '</div>';
            if (!$plan) {
                echo '<section class="panel"><h2>' . self::fpText('Загрузить план', 'Upload floor plan') . '</h2><form method="post" class="form" enctype="multipart/form-data">'
                    . Csrf::field() . '<input type="hidden" name="action" value="upload">';
                self::floorPlanFields('', 18);
                echo '<label>' . Util::h($limits) . '<input type="file" name="image" required accept="image/png,image/jpeg" data-max-bytes="'
                    . (FloorPlans::MAX_MIB * 1024 * 1024) . '" data-limit-message="' . Util::h($limits) . '"></label><button class="btn primary">' . self::fpText('Загрузить', 'Upload') . '</button></form></section>';
                return;
            }
            self::renderMapProviderConfig();
            self::floorPlanData([$plan]);
            echo '<section class="panel"><h2>' . self::fpText('Привязка плана', 'Align floor plan') . '</h2><form method="post" id="fp-calibrate" class="form">'
                . Csrf::field() . '<input type="hidden" name="action" value="calibrate">';
            self::floorPlanFields($plan['name'], $plan['min_zoom']);
            echo '<p>' . self::fpText('Выберите A, отметьте угол на плане и тот же угол на карте или введите широту и долготу. Повторите для B. При изменении привязки координаты камер сохраняются.', 'Select A and mark the same corner on the plan and the map, or enter its latitude and longitude. Repeat for B. Realigning the plan preserves camera coordinates.') . '</p>';
            echo '<div class="fp-points">';
            foreach (['a','b'] as $i => $key) {
                $p = $plan['anchors'][$i] ?? [];
                echo '<fieldset><legend><label><input type="radio" name="point" value="' . $key . '"' . ($i === 0 ? ' checked' : '') . '> ' . self::fpText('Точка ', 'Point ') . strtoupper($key) . '</label></legend>';
                foreach (['x','y'] as $axis) {
                    echo '<input type="hidden" name="' . $key . '_' . $axis . '" value="' . Util::h((string)($p[$axis] ?? '')) . '">';
                }
                foreach (['lat' => self::fpText('Широта', 'Latitude'), 'lng' => self::fpText('Долгота', 'Longitude')] as $axis => $label) {
                    $limit = $axis === 'lat' ? '85.051128' : '180';
                    echo '<label>' . $label . '<input type="number" step="any" min="-' . $limit . '" max="' . $limit . '" required name="' . $key . '_' . $axis . '" value="' . Util::h((string)($p[$axis] ?? '')) . '"></label>';
                }
                echo '</fieldset>';
            }
            echo '</div><div class="fp-panes"><div><strong>' . self::fpText('План', 'Floor plan') . '</strong><div id="fp-paper" class="fp-map"></div></div><div><strong>' . self::fpText('Карта и совмещение', 'Map and alignment') . '</strong><div id="fp-geo" class="fp-map"></div></div></div><button class="btn primary">' . self::fpText('Сохранить привязку', 'Save alignment') . '</button></form></section>';
            if ($plan['anchors']) self::floorPlanPlacement($plan);
            echo '<details class="panel"><summary>' . self::fpText('Удалить план', 'Delete plan') . '</summary><form method="post" class="form">' . Csrf::field()
                . '<input type="hidden" name="action" value="delete"><label class="check"><input type="checkbox" name="confirmed" value="1" required> '
                . self::fpText('Удалить этот план и отметки камер на нём', 'Delete this plan and its camera placements') . '</label><button class="btn danger">' . self::fpText('Удалить', 'Delete') . '</button></form></details>';
        });
    }

    private static function floorPlanFields(string $name, int $zoom): void
    {
        echo '<div class="form-row"><label>' . self::fpText('Название плана', 'Plan name') . '<input name="name" maxlength="160" required value="' . Util::h($name) . '"></label><label>' . self::fpText('Показывать с масштаба', 'Show from zoom level') . '<input type="number" name="min_zoom" min="0" max="24" required value="' . $zoom . '"></label></div>';
    }

    private static function floorPlanPlacement(array $plan): void
    {
        $rows = DB::pdo()->query('SELECT c.id,c.name,fp.plan_id,c.latitude,c.longitude,c.direction_deg,c.view_angle_deg,p.name AS plan_name FROM cameras c LEFT JOIN floor_plan_cameras fp ON fp.camera_id=c.id LEFT JOIN floor_plans p ON p.id=fp.plan_id ORDER BY c.name,c.id')->fetchAll();
        echo '<section class="panel" id="fp-placement"><h2>' . self::fpText('Камеры на плане', 'Cameras on plan') . '</h2><form method="post" id="fp-place" class="form">' . Csrf::field()
            . '<input type="hidden" name="revision" value="' . FloorPlans::revision($plan['anchors']) . '">'
            . '<label>' . self::fpText('Камера', 'Camera') . '<select name="camera" required><option value="">' . self::fpText('Выберите камеру', 'Select a camera') . '</option>';
        foreach ($rows as $row) {
            $here = $row['plan_id'] === $plan['id'];
            echo '<option value="' . (int)$row['id'] . '"' . ((int)($_GET['camera'] ?? 0) === (int)$row['id'] ? ' selected' : '') . ($here ? ' data-lat="' . Util::h($row['latitude'] ?? '') . '" data-lng="' . Util::h($row['longitude'] ?? '') . '"' : '')
                . ' data-direction="' . (int)$row['direction_deg'] . '" data-angle="' . (int)$row['view_angle_deg'] . '"'
                . ' data-name="' . Util::h($row['name']) . '">' . Util::h($row['name'] . ($row['plan_name'] ? ' · ' . $row['plan_name'] : '')) . '</option>';
        }
        echo '</select></label><div><button type="button" class="btn" data-pick-camera disabled>' . self::fpText('Выбрать по метке', 'Select by marker') . '</button></div><div class="form-row"><label>' . self::fpText('Направление (°, 0 — север)', 'Direction (°, 0 is north)')
            . '<input name="direction_deg" type="number" min="0" max="359" required disabled></label><label>' . self::fpText('Угол обзора (°)', 'Field of view (°)')
            . '<input name="view_angle_deg" type="number" min="1" max="180" required disabled></label></div>'
            . '<p role="status" data-select="' . self::fpText('Выберите камеру в списке или щёлкните её метку на плане.', 'Choose a camera from the list or click its marker on the plan.') . '"'
            . ' data-place="' . self::fpText('Щёлкните внутри рамки плана, чтобы задать положение камеры. Для поворота сектора потяните за точку на его конце.', 'Click inside the plan outline to position the camera. Drag the handle at the tip of the sector to rotate it.') . '"'
            . ' data-pending="' . self::fpText('Положение выбрано. Можно уточнить точку, повернуть сектор или сохранить изменения.', 'Position selected. You can adjust the point, rotate the sector or save your changes.') . '"'
            . ' data-outside="' . self::fpText('Точка за границей изображения. Щёлкните внутри рамки плана.', 'This point is outside the image. Click inside the plan outline.') . '"></p>'
            . '<input type="hidden" name="x"><input type="hidden" name="y"><div id="fp-camera-map" class="fp-map"></div><div class="fp-toolbar"><button class="btn primary" name="action" value="place" disabled>' . self::fpText('Сохранить изменения', 'Save changes') . '</button><button class="btn" name="action" value="unplace" formnovalidate disabled>' . self::fpText('Снять с плана', 'Remove from plan') . '</button></div></form></section>';
    }
}
