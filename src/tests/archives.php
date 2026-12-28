<?php
declare(strict_types=1);

use App\BoardExport;
use App\BoardFile;
use App\BoardImport;
use App\Boards;
use App\Database;
use App\People;
use Symfony\Component\HttpFoundation\File\UploadedFile;

// Exercise the upgrade on a populated copy of the pre-archive schema.
$path = tempnam(sys_get_temp_dir(),'test-upgrade-');
try {
    $legacy = new PDO('sqlite:'.$path);
    foreach (['schema','roles','delegation','images','drop_presets'] as $migration) {
        $legacy->exec(file_get_contents(__DIR__.'/../data/'.$migration.'.sql'));
    }
    $legacy->exec("INSERT INTO users(subject,telegram_id,name) VALUES('seller','456','Real user');
        INSERT INTO boards(owner,name) VALUES(1,'Existing');
        INSERT INTO members(board,user) VALUES(1,1);
        INSERT INTO lanes(board,name,color,position) VALUES(1,'Before','blue',0);
        INSERT INTO cards(lane,title,assignee,position,label) VALUES(1,'Before import',1,0,'Дизайн');
        INSERT INTO comments(card,author,body,created) VALUES(1,1,'Original note',12345)");
    $legacy->prepare("INSERT INTO pictures(card,comment,mime,content) VALUES(1,1,'image/png',CAST(? AS BLOB))")->execute([$png]);
    unset($legacy);
    $upgraded = new Database($path);
    $ids = $upgraded->all('SELECT archive_id FROM lanes UNION SELECT archive_id FROM cards
        UNION SELECT archive_id FROM comments UNION SELECT archive_id FROM pictures');
    check(count($ids)===4 && !in_array(null,array_column($ids,'archive_id'),true)
        && $upgraded->value('PRAGMA user_version')===7,'version 5 upgrade assigns distinct portable identifiers');
    $oldBoard = (new Boards($upgraded))->view(1,1);
    check(count($oldBoard['tags'])===7 && $oldBoard['cards'][0]['tags']===[$oldBoard['tags'][0]['id']]
        && $oldBoard['tags'][0]['name']==='Дизайн','existing board keeps the default tags and previous label');
    check(!$oldBoard['members'][0]['phantom'] && $oldBoard['cards'][0]['assignee']===1
        && $oldBoard['comments'][0]['body']==='Original note' && $oldBoard['comments'][0]['images']===[1]
        && $upgraded->value('SELECT content FROM pictures WHERE id=1')===$png,'upgrade preserves real users, tasks, comments and original image bytes');
} finally {
    unset($legacy,$upgraded);
    foreach (['','-wal','-shm'] as $suffix) @unlink($path.$suffix);
}

$source = new Database(':memory:');
$boards = new Boards($source);
$export = new BoardExport($source,$boards);
$target = new Database(':memory:');
$dest = new Boards($target);
$import = new BoardImport($target,$dest);
$owner = People::login($source,['source-owner','42','Owner',null,null]);
$editor = People::login($source,['source-author','1555','Editor',null,null]);
$viewer = People::login($source,['source-viewer','99','Viewer',null,null]);
$local = People::login($target,['target-owner','1000','Local',null,null]);
$reader = People::login($target,['target-viewer','99','Viewer local',null,null]);
$id = $boards->create($owner,['name'=>'Моя доска','public'=>true]);
$source->run("INSERT INTO members(board,user,role,can_invite) VALUES(?,?,'editor',1),(?,?,'viewer',0)",$id,$editor,$id,$viewer);
[$first,$second] = $boards->view($owner,$id)['lanes'];
$full = ['comments'=>true,'attachments'=>true,'members'=>true];
$none = array_fill_keys(BoardFile::OPTIONS,false);
$archive = tempnam(sys_get_temp_dir(),'test-board-');
$image = tempnam(sys_get_temp_dir(),'test-image-');
try {
    file_put_contents($image,$png);
    $upload = new UploadedFile($image,'photo.png',null,null,true);
    $boards->change($editor,$id,'add-card',['lane'=>$first['id'],'title'=>'First','description'=>'Text','label'=>'Дизайн',
        'assignee'=>$editor,'due'=>'2027-01-03','uploads'=>[$upload]]);
    $card = $boards->view($owner,$id)['cards'][0]['id'];
    $boards->change($editor,$id,'comment',['card'=>$card,'body'=>'Feedback','uploads'=>[$upload]]);
    $boards->change($owner,$id,'add-card',['lane'=>$first['id'],'title'=>'Newest']);
    $boards->change($owner,$id,'add-card',['lane'=>$second['id'],'title'=>'Not selected']);
    denied(403,fn()=>$export->save($editor,$id,$full,$archive),'only the owner can export');
    check($export->save($owner,$id,$full,$archive)==='Моя_доска.board','portable Unicode archive name');
    $zip = BoardFile::open($archive);
    $manifest = BoardFile::manifest($zip);
    $preview = BoardFile::preview($manifest);
    check($zip->numFiles===3 && count($preview['lanes'])===4 && $preview['lanes'][0]['attachments']===2,'all lanes and both image types in ZIP');
    $zip->close();
    $copy = $import->restore($local,null,$archive,$full);
    $result = $dest->view($local,$copy);
    check($result['owner']===$local && !$result['public'] && count($result['lanes'])===4 && count($result['cards'])===3,
        'private board with imported lanes, no extra defaults');
    $column = array_values(array_filter($result['cards'],fn($c)=>$c['lane']===$result['lanes'][0]['id']));
    $restored = $column[1];
    $note = $result['comments'][0];
    check($column[0]['title']==='Newest' && $restored['title']==='First' && $restored['description']==='Text'
        && $restored['due']==='2027-01-03' && $restored['label']==='Дизайн','card order, dates and fields preserved');
    check($dest->picture($local,$copy,$restored['images'][0])['content']===$png && $dest->picture($local,$copy,$note['images'][0])['content']===$png
        && $note['body']==='Feedback','images remain attached to card and comment');
    check($note['phantom']===1 && $restored['assignee']===$note['author'] && count($result['members'])===4,
        'unknown user is a single pending assignee and author');
    check($dest->view($reader,$copy)['role']==='viewer','different local row ids, matching Telegram account and read-only role');
    $signed = $target->atomic(fn()=>People::login($target,$telegram->verify($sign([]),'auth-request')));
    $linked = $dest->view($signed,$copy);
    check($signed===$restored['assignee'] && $linked['comments'][0]['author']===$signed && !$linked['comments'][0]['phantom']
        && $linked['comments'][0]['name']==='Member' && $linked['role']==='editor' && $linked['can_invite']===1
        && $dest->index($signed)['boards'][0]['id']===$copy,'verified login binds pending account, permissions, directory and authorship');
    denied(403,fn()=>$import->restore($signed,$copy,$archive,$full),'only the owner can merge into an existing board');
    $dest->change($local,$copy,'role',['user'=>$signed,'role'=>'viewer']);
    $dest->change($local,$copy,'add-card',['lane'=>$result['lanes'][0]['id'],'title'=>'Local']);
    $boards->change($owner,$id,'edit-lane',['lane'=>$second['id'],'name'=>'Updated lane','color'=>'green']);
    $boards->change($owner,$id,'edit-card',['lane'=>$second['id'],'card'=>$card,'version'=>1,'title'=>'Changed','assignee'=>$editor]);
    $boards->change($owner,$id,'add-card',['lane'=>$second['id'],'title'=>'Added task']);
    $boards->change($owner,$id,'add-lane',['name'=>'Added lane','color'=>'pink']);
    $export->save($owner,$id,$full,$archive);
    for ($i=0;$i<2;$i++) $import->restore($local,$copy,$archive,$full);
    $merged = $dest->view($signed,$copy);
    check($merged['role']==='viewer' && $merged['owner']===$local && !$merged['public'],'merge preserves local permissions, owner and visibility');
    check(count($merged['lanes'])===5 && $merged['lanes'][1]['name']==='Updated lane' && count($merged['cards'])===5
        && count($merged['comments'])===1 && $target->value('SELECT count(*) FROM pictures')===2,'repeated import merges without duplicates or local deletions');
    $moved = $target->one('SELECT title,lane FROM cards WHERE id=?',$restored['id']);
    check($moved['title']==='Changed' && $moved['lane']===$merged['lanes'][1]['id'],'existing task moves with stable id');
    $single = $import->restore($local,null,$archive,['lanes'=>[$preview['lanes'][1]['id']],'comments'=>false,'members'=>false]+$full);
    $one = $dest->view($local,$single);
    check(count($one['lanes'])===1 && count($one['members'])===1 && !$one['comments'] && count($one['cards'])===3
        && count($one['cards'][1]['images'])===2 && $one['cards'][1]['assignee']===null,'selective import keeps images without comments or members');
    $export->save($owner,$id,['lanes'=>[$second['id']],'members'=>false,'attachments'=>false]+$full,$archive);
    $zip = BoardFile::open($archive);
    $data = BoardFile::manifest($zip);
    check(count($data['lanes'])===1 && !$data['people'] && $zip->numFiles===1 && !str_contains(json_encode($data),'tg:'),
        'selective export excludes users, other lanes and image data');
    $zip->close();
    $partial = $import->restore($local,null,$archive,$full);
    $reduced = $dest->view($local,$partial);
    check($reduced['comments'][0]['name']==='Автор скрыт' && !$reduced['comments'][0]['images'] && count($reduced['members'])===1,
        'import respects omitted data');
    $import->restore($local,$copy,$archive,$full);
    $updated = $dest->view($local,$copy);
    check($updated['comments'][0]['author']===$signed && count($updated['comments'][0]['images'])===1
        && $target->value('SELECT assignee FROM cards WHERE id=?',$restored['id'])===$signed,'omitted fields survive merge');
    $another = $dest->create($local,['name'=>'Existing','public'=>false]);
    $import->restore($local,$another,$archive,$none);
    $separate = $dest->view($local,$another);
    check(count($separate['lanes'])===5 && $separate['lanes'][4]['name']==='Updated lane' && count($separate['cards'])===3
        && !$separate['comments'],'separate column added to an unrelated board without leaking data between boards');
    $boards->change($owner,$id,'move-lane',['lane'=>$second['id'],'target'=>$first['id']]);
    $export->save($owner,$id,$full,$archive);
    $import->restore($local,$copy,$archive,$none);
    check($dest->view($local,$copy)['lanes'][0]['id']===$merged['lanes'][1]['id'],'merge updates the order of previously imported columns');
    $boards->change($owner,$id,'remove',['user'=>$editor]);
    $export->save($owner,$id,$full,$archive);
    $former = $import->restore($local,null,$archive,$full);
    check($dest->view($local,$former)['comments'][0]['author']===$signed,'former member remains the comment author');
    denied(404,fn()=>$dest->view($signed,$former),'former author does not regain access');
    $oidc = People::login($target,['subject-only',null,'Existing user',null,null]);
    check((new People($target))->resolve('oidc:'.hash('sha256','subject-only'),'Name')===$oidc,'subject-only profile matches without a duplicate');
    $export->save($owner,$id,$full,$archive);
    $zip = new ZipArchive();
    $zip->open($archive);
    $zip->addFromString($zip->getNameIndex(0),'invalid image');
    $zip->close();
    $before = $target->value('SELECT COUNT(*) FROM boards');
    denied(422,fn()=>$import->restore($local,null,$archive,$full),'corrupt image rejected');
    check($before===$target->value('SELECT COUNT(*) FROM boards'),'full import rolled back on invalid attachment');
    $zip->open($archive);
    $zip->addFromString('../file','bad');
    $zip->close();
    denied(422,fn()=>$import->restore($local,null,$archive,$none),'unexpected paths rejected even with attachments off');
} finally {
    @unlink($archive);
    @unlink($image);
}
