<?php
use App\Services\Portal;
use Symfony\Component\HttpKernel\Exception\HttpException;

require __DIR__.'/../backend/vendor/autoload.php';
$app = require __DIR__.'/../backend/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:', 'database.connections.sqlite.url'=>null]);
(require __DIR__.'/../backend/database/migrations/0001_01_01_000000_create_users_table.php')->up();
(require __DIR__.'/../backend/database/migrations/2026_01_01_000000_create_portal_tables.php')->up();
$p = new Portal;
$p->write('employees','emp',['employment_status'=>'Active','email_address'=>'test@example.com']);
$p->write('projects','proj',['project_name'=>'Example','project_code'=>'ABC','assigned_employees'=>['emp']]);
$actor = ['id'=>'emp','role'=>'Employee'];
$record = ['reporting_date'=>'2026-11-30','employee_name'=>'emp'];
$save = fn ($tasks,$id=null,$removed=[]) => $p->transaction(fn () => $p->mutate($actor,'eod',$id,$id?'PATCH':'POST',
    ['tasks'=>$tasks,'record'=>$record,'removed'=>$removed,'submit'=>true]));
$task = ['project'=>'proj','task_name'=>'Review','duration'=>60];
foreach ([$task, $task + ['activity_description'=>'   ']] as $invalid) {
    try {
        $save([$invalid]);
        throw new Exception('Expected description rejection');
    } catch (Illuminate\Validation\ValidationException $error) {
        if (!isset($error->errors()['tasks.0.activity_description']) || $p->records('eod')->exists()) throw $error;
    }
}
$task['activity_description'] = 'Checked requirements';
try {
    $save([$task,array_replace($task,['duration'=>1440])]);
    throw new Exception('Expected rejection');
} catch (HttpException $error) {
    if ($error->getStatusCode()!==422 || $p->records('eod')->exists() || $p->records('activities')->exists()) throw $error;
}
$id = $save([$task,array_replace($task,['duration'=>150,'task_name'=>'Testing'])]);
$day = $p->record('eod',$id);
if ($day->status!=='Submitted' || $day->payload['total_working_hours']!=3.5) throw new Exception('Incorrect day');
$ids = $p->records('activities')->orderBy('id')->pluck('external_id')->all();
if ($p->record('activities',$ids[0])->payload['activity_description']!=='Checked requirements') throw new Exception('Missing description');
$save([array_replace($task,['activity_description'=>'Updated requirements','id'=>$ids[0],'duration'=>90])],$id,[$ids[1]]);
if ($p->record('activities',$ids[0])->payload['activity_description']!=='Updated requirements') throw new Exception('Description edit failed');
if ($p->record('eod',$id)->payload['total_working_hours']!=1.5) throw new Exception('Incorrect edit');
config(['portal.week_start'=>1]);
$week = $p->transaction(fn () => $p->mutate($actor,'weekly',null,'POST',[
    'transition'=>'submit','weekStart'=>'2026-11-30',
]));
$report = $p->record('weekly',$week)->payload;
if ($report['Total_Working_Hours']!=1.5 || !str_contains($report['Daily_Activities_Summary'],'Review (1.5 h)')) throw new Exception('Incorrect week');
echo "Daily activities and weekly totals passed.\n";
