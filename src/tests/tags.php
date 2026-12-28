<?php
declare(strict_types=1);

use App\BoardExport;
use App\BoardFile;
use App\BoardImport;
use App\Boards;
use App\Database;

$db = new Database(':memory:');
$boards = new Boards($db);
$db->run("INSERT INTO users(subject,telegram_id,name) VALUES('a','1','Owner'),('b','2','Editor'),('c','3','Viewer')");
$board = $boards->create(1,['name'=>'Tags','public'=>false]);
$db->run("INSERT INTO members(board,user,role) VALUES(?,2,'editor'),(?,3,'viewer')",$board,$board);
$view = fn()=>$boards->view(1,$board);
$edit = fn($action,$data)=>$db->atomic(fn()=>$boards->change(2,$board,$action,$data));
$defaults = $view()['tags'];
[$one,$two] = array_column($view()['lanes'],'id');
check(array_column($defaults,'name')===['Дизайн','Разработка','Маркетинг','Контент','Аналитика','Команда','Исследование'],
    'clean boards include the seven standard tags');
foreach (['add-tag','edit-tag','delete-tag'] as $action) {
    denied(403,fn()=>$boards->change(3,$board,$action,[]),'viewer cannot '.$action);
}
$urgent = $edit('add-tag',['name'=>'Срочно','color'=>'#AC0F89'])['id'];
$unused = $edit('add-tag',['name'=>'На потом','color'=>'#77abba'])['id'];
denied(409,fn()=>$edit('add-tag',['name'=>'  СРОЧНО ','color'=>'#ffffff']),'duplicate tag names ignore spaces and Cyrillic case');
denied(422,fn()=>$edit('add-tag',['name'=>'','color'=>'#ffffff']),'empty tag rejected');
denied(422,fn()=>$edit('add-tag',['name'=>'Test','color'=>'red']),'only full hex colors are accepted');
$edit('delete-tag',['tag'=>$defaults[6]['id']]);
$other = $boards->create(1,['name'=>'Other','public'=>false]);
$foreign = $boards->view(1,$other)['tags'][0]['id'];
check(count($boards->view(1,$other)['tags'])===7,'editing one board leaves defaults on new boards unchanged');
denied(404,fn()=>$edit('edit-tag',['tag'=>$foreign,'name'=>'Wrong','color'=>'#000000']),'cannot edit a tag on another board');
denied(404,fn()=>$edit('delete-tag',['tag'=>$foreign]),'cannot delete a tag on another board');
$card = ['title'=>'Tagged','lane'=>$one];
foreach ([[$foreign],[$urgent,$urgent],['1'],null] as $bad) {
    denied(422,fn()=>$edit('add-card',$card+['tags'=>$bad]),'invalid or foreign tag selection rejected');
}
$design = $defaults[0]['id'];
$task = $edit('add-card',$card+['tags'=>[$design,$urgent]])['id'];
check($view()['cards'][0]['tags']===[$design,$urgent],'multiple tags on one task');
denied(409,fn()=>$edit('edit-card',$card+['card'=>$task,'version'=>1,'label'=>'Дизайн']),'old clients cannot silently discard secondary tags');
$edit('edit-tag',['tag'=>$urgent,'name'=>'Высокий приоритет','color'=>'#fe0055']);
check(array_column($view()['tags'],null,'id')[$urgent]['color']==='#fe0055' && $view()['cards'][0]['tags']===[$design,$urgent],
    'renaming and recoloring a tag preserves its assignments');
$export = new BoardExport($db,$boards);
$import = new BoardImport($db,$boards);
$file = tempnam(sys_get_temp_dir(),'test-tags-');
$flags = array_fill_keys(BoardFile::OPTIONS,false);
try {
    $export->save(1,$board,$flags,$file);
    $zip = BoardFile::open($file);
    $data = BoardFile::manifest($zip);
    $zip->close();
    check($data['version']===2 && count($data['tags'])===8 && count($data['lanes'][0]['cards'][0]['tags'])===2,
        'full export includes unused tags, colors and portable references');
    $copy = $import->restore(1,null,$file,$flags);
    $opened = fn()=>$boards->view(1,$copy);
    $copyTags = $opened()['tags'];
    check(array_column($copyTags,'color','name')===array_column($view()['tags'],'color','name')
        && $opened()['cards'][0]['tags']===[$copyTags[0]['id'],$copyTags[6]['id']],
        'full copy keeps definitions, local IDs and assignments without recreating removed defaults');
    $partial = $import->restore(1,null,$file,['lanes'=>[$data['lanes'][0]['id']]]+$flags);
    check(count($boards->view(1,$partial)['tags'])===2,'selective import only includes tags used by selected columns');
    $edit('edit-tag',['tag'=>$urgent,'name'=>'Срочно','color'=>'#123456']);
    $export->save(1,$board,['lanes'=>[$one]]+$flags,$file);
    $zip = BoardFile::open($file);
    check(count(BoardFile::manifest($zip)['tags'])===2,'column file excludes unused tags');
    $zip->close();
    $import->restore(1,$copy,$file,$flags);
    $import->restore(1,$copy,$file,$flags);
    check(count($opened()['tags'])===8 && $opened()['tags'][6]['name']==='Срочно' && $opened()['tags'][6]['color']==='#123456'
        && $opened()['cards'][0]['tags']===[$copyTags[0]['id'],$copyTags[6]['id']],'repeated import updates stable tags without duplicates');
    $import->restore(1,$other,$file,$flags);
    $merge = $boards->view(1,$other);
    check(count($merge['tags'])===8 && $merge['cards'][0]['tags']===[$foreign,$merge['tags'][7]['id']],
        'same-name default tag on another board is reused');
    $write = function ($payload) use ($file) {
        $zip = BoardFile::open($file,true);
        $zip->addFromString('board.json',json_encode($payload,JSON_THROW_ON_ERROR));
        $zip->close();
    };
    $data['lanes'][0]['cards'][0]['tags'][] = str_repeat('0',32);
    $write($data);
    denied(422,fn()=>$import->restore(1,$copy,$file,$flags),'reject references to unknown tags in archives');
    $data['version'] = 1;
    unset($data['tags'],$data['lanes'][0]['cards'][0]['tags']);
    $data['lanes'][0]['cards'][0]['label'] = 'Контент';
    $write($data);
    $old = $boards->view(1,$import->restore(1,null,$file,$flags));
    check(count($old['tags'])===7 && $old['cards'][0]['tags']===[$old['tags'][3]['id']],'v1 archives import the old single label');
} finally {
    @unlink($file);
}
$edit('delete-tag',['tag'=>$urgent]);
check($view()['cards'][0]['tags']===[$design] && $view()['cards'][0]['version']===2 && count($opened()['cards'][0]['tags'])===2,
    'deleting a tag detaches it only on its board, preserves cards and invalidates stale drafts');
$edit('edit-card',$card+['tags'=>[],'card'=>$task,'version'=>2]);
check($view()['cards'][0]['tags']===[],'task tags can be cleared');
