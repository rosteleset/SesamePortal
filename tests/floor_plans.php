<?php

declare(strict_types=1);

use SesamePortal\DB;
use SesamePortal\FloorPlans;
use SesamePortal\Repo;

require __DIR__ . '/../app/Portal.php';
putenv('SESAME_PORTAL_DB_DSN=sqlite::memory:');
DB::migrate();
$pdo = DB::pdo();
function checkPlan(bool $pass, string $message): void
{
    if (!$pass) throw new RuntimeException($message);
}
$id = str_repeat('a', 24);
$pdo->prepare("INSERT INTO floor_plans(id,name,width,height,min_zoom,mime,image_data) VALUES(?,'Test',600,400,18,'image/png','')")->execute([$id]);
$pdo->exec("INSERT INTO cameras(name,source_url,dvr_stream_name,created_at,updated_at) VALUES('Plan test','','plan-test','now','now')");
$camera = (int)$pdo->lastInsertId();
$input = ['name'=>'Test', 'min_zoom'=>22, 'a_x'=>10, 'a_y'=>20, 'a_lat'=>55, 'a_lng'=>35,
    'b_x'=>500, 'b_y'=>300, 'b_lat'=>55.00012, 'b_lng'=>35.00018];
FloorPlans::calibrate(FloorPlans::find($id), $input);
$plan = FloorPlans::find($id);
$rev = FloorPlans::revision($plan['anchors']);
FloorPlans::place($plan, $camera, 500, 300, $rev);
$position = fn () => $pdo->query('SELECT latitude,longitude FROM cameras')->fetch();
$row = $position();
checkPlan(abs($row['latitude'] - $input['b_lat']) < 1e-10 && abs($row['longitude'] - $input['b_lng']) < 1e-10, 'Second anchor must map exactly');
$settings = fn () => array_map('intval', $pdo->query('SELECT direction_deg,view_angle_deg FROM cameras')->fetch(PDO::FETCH_NUM));
FloorPlans::place($plan, $camera, '', '', $rev, '359', '1');
checkPlan($position() === $row && $settings() === [359, 1], 'Editing angles alone preserves exact coordinates');
FloorPlans::place($plan, $camera, null, null, $rev, '0');
checkPlan($settings() === [0, 1], 'A direction edit preserves the field of view');
foreach ([[360, 60], [-1, 180], [0, 181], [20, 0], [1.5, 90], [90, '']] as [$direction, $angle]) {
    try {
        FloorPlans::place($plan, $camera, 123, 123, $rev, $direction, $angle);
        throw new RuntimeException('Invalid camera angles accepted');
    } catch (InvalidArgumentException $expected) {
        checkPlan($position() === $row && $settings() === [0, 1], 'Invalid edit must leave both angles and position intact');
    }
}
$otherId = str_repeat('b', 24);
$pdo->prepare("INSERT INTO floor_plans(id,name,width,height,min_zoom,mime,image_data,anchors) SELECT ?,name,width,height,min_zoom,mime,image_data,anchors FROM floor_plans WHERE id=?")->execute([$otherId, $id]);
$other = FloorPlans::find($otherId);
try {
    FloorPlans::place($other, $camera, '', '', $rev, 240, 66);
    throw new RuntimeException('Angles-only update unexpectedly moved a camera from another plan');
} catch (InvalidArgumentException $expected) {
    checkPlan(FloorPlans::forCamera($camera)['id'] === $id && $settings() === [0, 1], 'Angles-only edits require the camera on the current plan');
}
FloorPlans::place($other, $camera, 20, 20, $rev, 90, 180);
checkPlan(FloorPlans::forCamera($camera)['id'] === $otherId && $position() !== $row && $settings() === [90, 180], 'Save placement and angles together');
FloorPlans::place($plan, $camera, 500, 300, $rev);
checkPlan($position() === $row && $settings() === [90, 180], 'Position-only save preserves angles');
$projected = FloorPlans::geographicPoint($plan['anchors'], 255, 160);
checkPlan(abs($projected[0] - 55.00006) < 1e-9 && abs($projected[1] - 35.00009) < 1e-9, 'Rotated midpoint');
FloorPlans::calibrate($plan, array_merge($input, ['b_lat'=>55.00014]));
checkPlan($position() === $row, 'Realigning the image must preserve camera coordinates');
try {
    FloorPlans::place($plan, $camera, null, null, $rev, 5, 6);
    throw new RuntimeException('Stale calibration accepted');
} catch (InvalidArgumentException $expected) {
    checkPlan($expected->getMessage() === 'revision' && $settings() === [90, 180], 'Stale calibration response');
}
checkPlan(!Repo::floorPlanAllowed(['id'=>999,'role'=>'user'], $id), 'Plan must require camera access');
$pdo->exec("INSERT INTO users(login,password_hash,role,created_at) VALUES('reader','test','user','now')");
$user = ['id'=>(int)$pdo->lastInsertId(),'role'=>'user'];
$pdo->exec("INSERT INTO portal_groups(name,created_at) VALUES('Allowed','now')");
$group = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO user_groups(user_id,group_id) VALUES(?,?)')->execute([$user['id'],$group]);
$pdo->prepare('INSERT INTO camera_groups(camera_id,group_id) VALUES(?,?)')->execute([$camera,$group]);
checkPlan(Repo::floorPlanAllowed($user, $id), 'Plan must follow camera permissions');
checkPlan(count(Repo::accessibleMapCameras($user)) === 1, 'Placed camera appears on the map');
$pdo->prepare('DELETE FROM floor_plans WHERE id=?')->execute([$id]);
checkPlan(!FloorPlans::forCamera($camera) && $position() === $row, 'Deleting a plan retains camera coordinates');
echo "Floor plan coordinates, access and lifecycle passed\n";
