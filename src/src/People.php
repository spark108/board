<?php
declare(strict_types=1);

namespace App;

use Symfony\Component\HttpKernel\Exception\HttpException;

final class People
{
    private ?array $bySubject = null;

    public function __construct(private Database $db) {}

    // Never use display names, usernames or an installation's integer row IDs to link accounts.
    public static function identity(array $user): string
    {
        if ($user['subject']==='archive:anonymous') return 'anonymous';
        if (str_starts_with($user['subject'],'archive:')) return substr($user['subject'],8);
        if (str_starts_with($user['subject'],'demo-')) return 'demo:'.$user['telegram_id'];
        return $user['telegram_id'] ? 'tg:'.$user['telegram_id'] : 'oidc:'.hash('sha256',$user['subject']);
    }

    public function resolve(string $key, string $name): int
    {
        $db = $this->db;
        $subject = 'archive:'.$key;
        $telegram = null;
        if (preg_match('/^tg:([1-9][0-9]{0,18})$/D',$key,$m)) {
            $telegram = $m[1];
            $existing = $db->one('SELECT id,subject FROM users WHERE telegram_id=?',$telegram);
            if ($existing && !str_starts_with($existing['subject'],'demo-')) return $existing['id'];
            if ($existing) $telegram = null;
        } elseif (preg_match('/^demo:([0-9]{1,19})$/D',$key,$m)) {
            $id = $db->value("SELECT id FROM users WHERE telegram_id=? AND subject LIKE 'demo-%'", $m[1]);
            if ($id) return $id;
        } elseif (preg_match('/^oidc:[a-f0-9]{64}$/D',$key)) {
            // Some verified profiles have only an OIDC subject. Keep the subject itself out of exports.
            if ($this->bySubject===null) {
                $this->bySubject = [];
                foreach ($db->all("SELECT id,subject FROM users WHERE phantom=0 AND subject NOT LIKE 'demo-%'") as $user) {
                    $this->bySubject['oidc:'.hash('sha256',$user['subject'])] = $user['id'];
                }
            }
            if (isset($this->bySubject[$key])) return $this->bySubject[$key];
        } elseif ($key!=='anonymous') {
            throw new HttpException(422,'Некорректный идентификатор участника в архиве.');
        }
        $db->run('INSERT INTO users(subject,telegram_id,name,phantom) VALUES(?,?,?,1)
            ON CONFLICT(subject) DO NOTHING',$subject,$telegram,$name);
        return (int)$db->value('SELECT id FROM users WHERE subject=?',$subject);
    }

    // Only called with the profile returned by Telegram::verify, inside a transaction.
    public static function login(Database $db, array $profile): int
    {
        [$subject,$telegram] = $profile;
        $real = $db->value('SELECT id FROM users WHERE phantom=0 AND (subject=? OR telegram_id=?)',$subject,$telegram);
        $pending = $db->all('SELECT id FROM users WHERE phantom=1 AND (telegram_id=? OR subject=?)',
            $telegram,'archive:oidc:'.hash('sha256',$subject));
        $id = $real ?: ($pending[0]['id'] ?? null);
        if (!$id) {
            $db->run('INSERT INTO users(subject,telegram_id,name,username,photo) VALUES(?,?,?,?,?)',...$profile);
            return $db->id();
        }
        foreach ($pending as $row) {
            $old = $row['id'];
            if ($old===$id) continue;
            $db->run('INSERT OR IGNORE INTO members(board,user,role,can_invite)
                SELECT board,?,role,can_invite FROM members WHERE user=?',$id,$old);
            $db->run('DELETE FROM members WHERE user=?',$old);
            $db->run('UPDATE cards SET assignee=? WHERE assignee=?',$id,$old);
            $db->run('UPDATE comments SET author=? WHERE author=?',$id,$old);
            $db->run('UPDATE OR IGNORE invites SET recipient=? WHERE recipient=?',$id,$old);
            $db->run('DELETE FROM invites WHERE recipient=?',$old);
            $db->run('DELETE FROM users WHERE id=? AND phantom=1',$old);
        }
        $db->run('UPDATE users SET subject=?,telegram_id=COALESCE(?,telegram_id),name=?,username=?,photo=?,phantom=0 WHERE id=?',
            ...[...$profile,$id]);
        return $id;
    }
}
