<?php
declare(strict_types=1);

use App\Boards;
use App\Database;
use App\Telegram;
use Firebase\JWT\JWT;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Exception\HttpException;

require dirname(__DIR__).'/vendor/autoload.php';

function check(bool $ok, string $test): void
{
    if (!$ok) throw new RuntimeException("Failed: $test");
    echo "OK $test\n";
}
function denied(int $status, Closure $test, string $name): void
{
    try { $test(); } catch (HttpException $e) {
        check($status === $e->getStatusCode(), $name);
        return;
    }
    throw new RuntimeException("Unexpected access: $name");
}

$db = new Database(':memory:');
$b = new Boards($db);
foreach (range(1,6) as $i) {
    $db->run('INSERT INTO users(subject,telegram_id,name) VALUES(?,?,?)', 'u'.$i, (string)$i, 'User '.$i);
}
$id = $b->create(1,['name'=>'Closed','public'=>false]);
$public = $b->create(2,['name'=>'Open','public'=>true]);
check(count($b->index(3)['boards'])===1, 'private boards hidden in directory');
denied(404, fn()=>$b->view(3,$id), 'private board hidden by id');
check(!$b->view(3,$public)['member'], 'public board visible to nonmembers');
denied(403,fn()=>$b->change(1,$public,'add-card',[]),'public read only');
$b->change(1,$id,'invite',['telegram'=>'2','role'=>'viewer']);
$direct = $b->index(2)['invitations'][0];
denied(410,fn()=>$b->respond(3,'join',['invite'=>$direct['id']]),'personal invitation cannot be transferred');
$b->respond(2,'join',['invite'=>$direct['id']]);
denied(410,fn()=>$b->respond(2,'join',['invite'=>$direct['id']]),'personal invitation single use');
$action = fn($user,$action,$data=[])=>$db->atomic(fn()=>$b->change($user,$id,$action,$data));
foreach (['move','comment','add-lane','move-lane','edit-lane','edit-card','delete-board','link','delegate'] as $name) {
    denied(403,fn()=>$action(2,$name),'viewer cannot '.$name);
}
$action(1,'delegate',['user'=>2,'allow'=>true]);
denied(403,fn()=>$action(2,'link',['role'=>'editor']),'delegation does not grant higher role');
$readLink = $action(2,'link',['role'=>'viewer']);
$b->respond(3,'join',$readLink);
check($b->view(3,$id)['role']==='viewer','delegated viewer can invite another viewer');
$action(1,'delegate',['user'=>2,'allow'=>false]);
denied(410,fn()=>$b->respond(4,'join',$readLink),'withdrawal revokes outstanding links');
$editLink = $action(1,'link',['role'=>'editor']);
$b->respond(2,'join',$editLink);
check($b->view(2,$id)['role']==='viewer','link cannot override existing role');
$b->respond(4,'join',$editLink);
denied(403,fn()=>$action(4,'settings'),'editor cannot manage visibility');
denied(403,fn()=>$action(4,'link',['role'=>'editor']),'editor needs explicit delegation');
denied(403,fn()=>$action(4,'delegate',['user'=>3,'allow'=>true]),'editor cannot grant delegation');
$action(1,'delegate',['user'=>4,'allow'=>true]);
$action(4,'invite',['telegram'=>'5','role'=>'editor']);
check(count($b->view(1,$id)['invites'])===2,'owner sees delegated invitations');
check(count($b->view(4,$id)['invites'])===1,'delegated inviter sees own invitations');
denied(403,fn()=>$action(4,'revoke',['invite'=>$b->view(1,$id)['invites'][1]['id']]),'only owner can revoke others invitations');
$action(1,'role',['user'=>4,'role'=>'viewer']);
check(!$b->index(5)['invitations'],'downgrade revokes elevated invitations');
$action(1,'role',['user'=>4,'role'=>'editor']);
$action(4,'add-lane',['name'=>'Test','color'=>'pink']);
$lanes = $b->view(1,$id)['lanes'];
$lane = $lanes[0]['id'];
$target = $lanes[4]['id'];
$foreign = $b->view(2,$public)['lanes'][0]['id'];
denied(404,fn()=>$action(4,'add-card',['lane'=>$foreign,'title'=>'wrong']),'cross-board creation prevented');
denied(422,fn()=>$action(4,'add-card',['lane'=>$lane,'title'=>'invalid','due'=>'broken']),'date validated');
$a = $action(4,'add-card',['lane'=>$lane,'title'=>'First'])['id'];
$c = $action(4,'add-card',['lane'=>$lane,'title'=>'Second'])['id'];
check(array_column($b->view(1,$id)['cards'],'id')===[$c,$a],'new cards on top');
$order = array_column($lanes, 'id');
$action(4,'move-lane',['lane'=>$lane,'target'=>$target]);
$after = $b->view(3,$id);
check(array_column($after['lanes'],'id')===[...array_slice($order,1),$lane], 'editor moves first lane to end for everyone');
check(array_column($after['cards'],'lane')===[$lane,$lane], 'lane move keeps cards attached');
denied(409,fn()=>$action(4,'move-lane',['lane'=>$lane,'target'=>$foreign]),'foreign lane is not a valid destination');
denied(404,fn()=>$action(4,'move-lane',['lane'=>$foreign,'target'=>$lane]),'foreign lane cannot be moved');
$action(1,'edit-lane',['lane'=>$lane,'target'=>$order[1],'name'=>'First','color'=>'blue']);
check(array_column($b->view(4,$id)['lanes'],'id')===$order, 'owner moves lane back in settings');
$action(4,'delete-lane',['lane'=>$order[2]]);
$action(4,'move-lane',['lane'=>$target,'target'=>$order[1]]);
check(array_column($b->view(1,$id)['lanes'],'id')===[$lane,$target,$order[1],$order[3]],'lane order handles gaps after deletion');
$move = ['card'=>$c,'version'=>1];
denied(404,fn()=>$action(4,'move',$move+['lane'=>$foreign]),'cross-board move prevented');
$action(4,'move',$move+['lane'=>$target]);
denied(409,fn()=>$action(1,'move',$move+['lane'=>$lane]),'stale writes rejected');
$action(4,'comment',['card'=>$c,'body'=>'Message']);
check($b->view(3,$id)['comments'][0]['body']==='Message','reader sees comments');
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
$tmp = tempnam(sys_get_temp_dir(), 'doska-test-');
try {
    file_put_contents($tmp, $png);
    $file = new UploadedFile($tmp, 'test.png', null, null, true);
    $action(1,'comment',['card'=>$c,'uploads'=>[$file]]);
    $image = $b->view(3,$id)['comments'][1]['images'][0];
    check($b->picture(3,$id,$image)['content']===$png, 'member can view image-only comment');
    denied(404,fn()=>$b->picture(5,$id,$image),'private image hidden from other users');
    denied(404,fn()=>$b->picture(5,$public,$image),'private image cannot be served via public board');
    denied(403,fn()=>$action(3,'comment',['card'=>$c,'uploads'=>[$file]]),'viewer cannot upload');
    file_put_contents($tmp, 'text');
    denied(422,fn()=>$action(1,'add-card',['title'=>'Bad','lane'=>$lane,'uploads'=>[$file]]),'reject non-image content');
    check(count($b->view(3,$id)['cards'])===2,'file error rolls back card creation');
} finally {
    unlink($tmp);
}
denied(404,fn()=>$b->change(2,$public,'comment',['card'=>$c,'body'=>'Wrong']),'cross-board comments prevented');
$action(1,'remove',['user'=>4]);
denied(404,fn()=>$b->view(4,$id),'removed member loses private access');
$action(1,'settings',['name'=>'Was private','public'=>true]);
check($b->view(5,$id)['public']===1,'visibility change');
$db->run('UPDATE invites SET expires=0');
denied(410,fn()=>$b->respond(6,'join',$editLink),'expired links rejected');
$action(1,'delete-board');
check($db->value('SELECT COUNT(*) FROM comments')===0, 'cascading deletion');
check($db->value('SELECT COUNT(*) FROM pictures')===0, 'images deleted with board');

// Local signing key and simulated provider, no real Telegram account or network.
$cnf = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
$key = openssl_pkey_new(['private_key_bits'=>2048]+(file_exists($cnf)?['config'=>$cnf]:[]));
$rsa = openssl_pkey_get_details($key)['rsa'];
$set = ['keys'=>[['kid'=>'test','alg'=>'RS256','kty'=>'RSA',
    'n'=>JWT::urlsafeB64Encode($rsa['n']), 'e'=>JWT::urlsafeB64Encode($rsa['e'])]]];
$provider = new MockHttpClient(new MockResponse(json_encode($set, JSON_THROW_ON_ERROR)));
$telegram = new Telegram('12345',$provider,new ArrayAdapter());
$payload = ['sub'=>'u-1','aud'=>'12345','iss'=>'https://oauth.telegram.org','name'=>'Member',
    'iat'=>time(),'exp'=>time()+60,'nonce'=>'auth-request','id'=>1555];
$sign = fn($claims)=>JWT::encode($claims+$payload,$key,'RS256','test');
check($telegram->verify($sign([]),'auth-request')[1]==='1555','Telegram token accepted with correct claims');
foreach (['iss'=>'other','aud'=>'123','exp'=>time()-1,'nonce'=>'other','iat'=>time()-700] as $attr=>$value) {
    denied(401,fn()=>$telegram->verify($sign([$attr=>$value]),'auth-request'),'incorrect '.$attr.' rejected');
}
denied(401,fn()=>$telegram->verify($sign([]).'xyz','auth-request'),'invalid signature rejected');

require __DIR__.'/archives.php';
require __DIR__.'/tags.php';
