<?php

declare(strict_types=1);

namespace AdultCore\Auth;

use PDO;
use RuntimeException;
use Throwable;

/** Email-token plus pre-enrolled MFA recovery; neither proof is sufficient alone. */
final class StaffPasswordRecovery
{
    public function __construct(private readonly PDO $pdo,private readonly string $root) {}

    /** @return array{email:string,token:string}|null */
    public function issueForEmail(string $candidate,?int $now=null):?array
    {
        $email=strtolower(trim($candidate));
        if (strlen($email)>190 || filter_var($email,FILTER_VALIDATE_EMAIL)===false) return null;
        $now??=time();
        $issued=date('Y-m-d H:i:s',$now);
        $expires=date('Y-m-d H:i:s',$now+1800);
        $this->pdo->beginTransaction();
        try {
            $q=$this->pdo->prepare("SELECT u.id,u.email FROM ac_users u
                JOIN ac_admin_mfa m ON m.user_id=u.id
                WHERE u.email=? AND u.status='active' AND u.role IN ('owner','admin','moderator')
                FOR UPDATE");
            $q->execute([$email]);
            $user=$q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($user)) { $this->pdo->commit(); return null; }
            $id=(int)$user['id'];
            $this->pdo->prepare('INSERT IGNORE INTO ac_staff_password_resets(user_id,created_at) VALUES (?,?)')
                ->execute([$id,$issued]);
            $q=$this->pdo->prepare('SELECT issued_at FROM ac_staff_password_resets WHERE user_id=? FOR UPDATE');
            $q->execute([$id]);
            $previous=$q->fetchColumn();
            if (is_string($previous) && strtotime($previous.' UTC')>$now-300) {
                $this->pdo->commit();
                return null;
            }
            $token=bin2hex(random_bytes(32));
            $q=$this->pdo->prepare('UPDATE ac_staff_password_resets
                SET token_sha256=?,issued_at=?,expires_at=? WHERE user_id=?');
            $q->execute([hash('sha256',$token),$issued,$expires,$id]);
            $this->pdo->commit();
            return ['email'=>(string)$user['email'],'token'=>$token];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    public function revokeUndelivered(string $token):void
    {
        if (preg_match('/^[a-f0-9]{64}$/D',$token)!==1) return;
        $q=$this->pdo->prepare('UPDATE ac_staff_password_resets
            SET token_sha256=NULL,issued_at=NULL,expires_at=NULL WHERE token_sha256=?');
        $q->execute([hash('sha256',$token)]);
    }

    public function reset(string $token,string $factor,string $password,string $confirmation):bool
    {
        if (!hash_equals($password,$confirmation)) throw new RuntimeException('New administrator passwords must match.');
        $password=StaffRepository::validatePassword($password);
        if (preg_match('/^[a-f0-9]{64}$/D',$token)!==1 || strlen($factor)<1 || strlen($factor)>64) return false;
        $hash=password_hash($password,PASSWORD_DEFAULT);
        if (!is_string($hash)) throw new RuntimeException('Staff credential creation unavailable.');
        $this->pdo->beginTransaction();
        try {
            $q=$this->pdo->prepare("SELECT r.user_id,u.password_hash,u.role,u.status
                FROM ac_staff_password_resets r JOIN ac_users u ON u.id=r.user_id
                WHERE r.token_sha256=? AND r.expires_at>UTC_TIMESTAMP() FOR UPDATE");
            $q->execute([hash('sha256',$token)]);
            $user=$q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($user) || $user['status']!=='active'
                || !RolePolicy::allows((string)$user['role'],'admin.access')) {
                $this->pdo->commit();
                return false;
            }
            $id=(int)$user['user_id'];
            if (password_verify($password,(string)$user['password_hash'])) {
                throw new RuntimeException('Choose a new password different from the current administrator password.');
            }
            $mfa=new AdminMfa($this->pdo,$this->root);
            if (!$mfa->enabledFor($id) || !$mfa->consumeInCurrentTransaction($id,trim($factor))) {
                $this->pdo->commit();
                return false;
            }
            $q=$this->pdo->prepare('UPDATE ac_users SET password_hash=?,staff_password_change_required=0,
                staff_session_epoch=staff_session_epoch+1 WHERE id=? AND status=\'active\'');
            $q->execute([$hash,$id]);
            if ($q->rowCount()!==1) throw new RuntimeException('Privileged password recovery failed.');
            $q=$this->pdo->prepare('UPDATE ac_staff_password_resets
                SET token_sha256=NULL,issued_at=NULL,expires_at=NULL WHERE user_id=? AND token_sha256=?');
            $q->execute([$id,hash('sha256',$token)]);
            if ($q->rowCount()!==1) throw new RuntimeException('Privileged password recovery failed.');
            $this->pdo->prepare('INSERT INTO ac_staff_actions(actor_id,staff_id,action,created_at)
                VALUES (?,?,\'password_recovered\',UTC_TIMESTAMP())')->execute([$id,$id]);
            $this->pdo->commit();
            return true;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }
}
