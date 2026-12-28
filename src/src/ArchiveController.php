<?php
declare(strict_types=1);

namespace App;

use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Routing\Attribute\Route;

final class ArchiveController
{
    private const DIR = __DIR__.'/../data/uploads/';
    private const TTL = 1800;

    #[Route('/api/archive/export', methods: ['POST'])]
    public function download(int $user, array $data, Database $db, BoardExport $export): BinaryFileResponse
    {
        $path = tempnam(sys_get_temp_dir(),'doska-export-');
        if (!$path) throw new HttpException(500);
        try {
            $name = $db->atomic(fn()=>$export->save($user,Input::id($data,'board'),$data,$path),false);
            clearstatcache(true,$path);
            $response = new BinaryFileResponse($path,200,['Content-Type'=>'application/zip'],false);
            return $response->setContentDisposition('attachment',$name,'board.board')->deleteFileAfterSend(true);
        } catch (\Throwable $e) {
            @unlink($path);
            throw $e;
        }
    }

    // One staged archive per session. The client never supplies a filesystem path.
    #[Route('/api/archive/part', name: 'archive_part', methods: ['POST'])]
    public function part(Request $request, int $user): JsonResponse
    {
        $session = $request->getSession();
        $size = $request->query->getInt('size');
        $offset = $request->query->getInt('offset',-1);
        $bytes = $request->getContent();
        // Allow for the ZIP directory in addition to the uncompressed data.
        BoardFile::check($size>0 && $size<=BoardFile::MAX_BYTES+2097152,'Выберите непустой архив до 514 МБ.');
        BoardFile::check($offset>=0 && $bytes!=='' && $offset+strlen($bytes)<=$size);
        if ($offset===0) {
            if (!is_dir(self::DIR) && !@mkdir(self::DIR,0700) && !is_dir(self::DIR)) throw new HttpException(500);
            foreach (glob(self::DIR.'*.part') ?: [] as $stale) {
                if (@filemtime($stale)<time()-self::TTL) @unlink($stale);
            }
            $previous = $session->remove('boardUpload');
            if ($previous) @unlink(self::DIR.$previous['token'].'.part');
            $upload = ['token'=>bin2hex(random_bytes(24)),'user'=>$user,'size'=>$size];
        } else {
            $upload = $this->upload($request,$user,$request->headers->get('X-Upload-Token'));
            BoardFile::check($size===$upload['size']);
        }
        $path = self::DIR.$upload['token'].'.part';
        try {
            BoardFile::check(!$offset || filesize($path)===$offset,'Нарушен порядок загрузки. Выберите файл заново.');
            if (file_put_contents($path,$bytes,FILE_APPEND|LOCK_EX)!==strlen($bytes)) throw new HttpException(500);
            $upload['ready'] = $offset+strlen($bytes)===$size;
            $upload['time'] = time();
            $session->set('boardUpload',$upload);
            $result = ['token'=>$upload['token']];
            if ($upload['ready']) {
                $zip = BoardFile::open($path);
                try {
                    $result['preview'] = BoardFile::preview(BoardFile::manifest($zip));
                } finally {
                    $zip->close();
                }
            }
            return new JsonResponse($result);
        } catch (\Throwable $e) {
            $session->remove('boardUpload');
            @unlink($path);
            throw $e;
        }
    }

    private function upload(Request $request, int $user, mixed $token): array
    {
        $upload = $request->getSession()->get('boardUpload');
        BoardFile::check($upload && $upload['user']===$user && is_string($token) && hash_equals($upload['token'],$token)
            && time()-$upload['time']<=self::TTL && is_file(self::DIR.$upload['token'].'.part'),
            'Файл недоступен. Выберите его заново.');
        return $upload;
    }

    #[Route('/api/archive/import', methods: ['POST'])]
    public function restore(Request $request, int $user, array $data, BoardImport $import): JsonResponse
    {
        $upload = $this->upload($request,$user,$data['token'] ?? null);
        BoardFile::check($upload['ready'],'Дождитесь окончания загрузки.');
        $target = isset($data['board']) ? Input::id($data,'board') : null;
        $path = self::DIR.$upload['token'].'.part';
        $id = $import->restore($user,$target,$path,$data);
        $request->getSession()->remove('boardUpload');
        @unlink($path);
        return new JsonResponse(['id'=>$id],$target===null ? 201 : 200);
    }

    #[Route('/api/archive/discard', methods: ['POST'])]
    public function discard(Request $request, int $user, array $data): JsonResponse
    {
        $upload = $request->getSession()->get('boardUpload');
        if ($upload && $upload['user']===$user && $upload['token']===($data['token'] ?? null)) {
            $request->getSession()->remove('boardUpload');
            @unlink(self::DIR.$upload['token'].'.part');
        }
        return new JsonResponse(['ok'=>true]);
    }
}
