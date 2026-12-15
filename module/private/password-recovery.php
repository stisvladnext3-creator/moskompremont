<?php
declare(strict_types=1);

function requestAccountPassword(PDO $db,array $config,array $body): void {
 $email=strtolower(field($body,'email',254));
 if(!filter_var($email,FILTER_VALIDATE_EMAIL))problem('Введите адрес электронной почты.');
 limitRate($db,'password-recovery',8);
 if(!authTablesReady($db)||!mailReady($config))problem('Восстановление временно недоступно. Обратитесь в поддержку.',503);
 query($db,'SELECT user_id FROM internet_password_recovery LIMIT 0');
 // Throttle the address even for unknown accounts. Only hashes go into the database.
 $bucket=hash('sha256','recovery|'.$email.'|'.intdiv(time(),900));
 query($db,'INSERT INTO internet_rate_limits(bucket,attempts,expires_at) VALUES (?,1,?) ON DUPLICATE KEY UPDATE attempts=attempts+1',[$bucket,time()+1800]);
 if((int)query($db,'SELECT attempts FROM internet_rate_limits WHERE bucket=?',[$bucket])->fetchColumn()>3)return;
 $found=query($db,'SELECT id,email,password_hash FROM internet_users WHERE email=?',[$email])->fetch();
 $plain=bin2hex(random_bytes(10));
 $hash=password_hash($plain,PASSWORD_DEFAULT);
 if(!$found||authState($db,(int)$found['id'])['deleted_at']!==null)return;
 $id=(int)$found['id'];
 $fingerprint=hash('sha256',$found['password_hash']);
 $db->beginTransaction();
 $current=activeAccount($db,$id,true);
 if(!hash_equals($current['password_hash'],$found['password_hash'])){$db->rollBack();return;}
 $recent=query($db,'SELECT user_id FROM internet_password_recovery WHERE user_id=? AND requested_at>DATE_SUB(UTC_TIMESTAMP(),INTERVAL 60 SECOND) FOR UPDATE',[$id])->fetchColumn();
 if($recent){$db->rollBack();return;}
 query($db,'INSERT INTO internet_password_recovery(user_id,original_fingerprint,pending_hash,requested_at,expires_at)
  VALUES (?,?,?,UTC_TIMESTAMP(),DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 HOUR))
  ON DUPLICATE KEY UPDATE original_fingerprint=VALUES(original_fingerprint),pending_hash=VALUES(pending_hash),requested_at=VALUES(requested_at),expires_at=VALUES(expires_at)',[$id,$fingerprint,$hash]);
 $db->commit();
 // Send directly. No password in the admin event stream, outbox, diagnostics or API response.
 try {
  $mailer=accountMailer(mailSettings($config));
  $mailer->addAddress($found['email']);
  $mailer->Subject='Мировой интернет — восстановление пароля';
  $url=rtrim($config['origin'],'/').'/'.(!empty($config['app_path'])?trim($config['app_path'],'/').'/':'').'account.html';
  $mailer->Body="Вы запросили восстановление пароля.\n\nНовый пароль: ".$plain.
   "\n\nВ течение часа войдите в личный кабинет с этим паролем и своей почтой.\n".$url.
   "\n\nПосле входа пароль из письма станет основным. Рекомендуем сменить его в кабинете.\nЕсли вы не запрашивали письмо, проигнорируйте его. Ваш текущий пароль продолжит работать.";
  $mailer->isHTML(false);
  $mailer->send();
 }catch(Throwable $e){
  query($db,'DELETE FROM internet_password_recovery WHERE user_id=? AND pending_hash=?',[$id,$hash]);
  error_log('Account recovery: '.mailErrorMessage($e));
 }
}

function updateAccountCredential(PDO $db,int $id,string $hash): void {
 query($db,'UPDATE internet_users SET password_hash=? WHERE id=?',[$hash,$id]);
 query($db,'INSERT INTO internet_auth_state(user_id,version) VALUES (?,2) ON DUPLICATE KEY UPDATE version=version+1',[$id]);
 query($db,'DELETE FROM internet_remember_tokens WHERE user_id=?',[$id]);
 query($db,'DELETE FROM internet_password_recovery WHERE user_id=?',[$id]);
 if(pushSettings($db))query($db,'DELETE FROM internet_push_devices WHERE user_id=?',[$id]);
}

function activateRecoveryPassword(PDO $db,array $user,string $password): ?array {
 $id=(int)$user['id'];
 try {
  $pending=query($db,'SELECT pending_hash,original_fingerprint FROM internet_password_recovery WHERE user_id=? AND expires_at>UTC_TIMESTAMP()',[$id])->fetch();
 }catch(PDOException $e){if($e->getCode()==='42S02')return null;throw $e;}
 if(!$pending||!hash_equals($pending['original_fingerprint'],hash('sha256',$user['password_hash']))||
    !password_verify($password,$pending['pending_hash']))return null;
 $db->beginTransaction();
 $current=activeAccount($db,$id,true);
 $locked=query($db,'SELECT pending_hash FROM internet_password_recovery WHERE user_id=? AND expires_at>UTC_TIMESTAMP() FOR UPDATE',[$id])->fetchColumn();
 if(!$locked||!hash_equals($pending['pending_hash'],$locked)||!hash_equals($current['password_hash'],$user['password_hash'])){
  $db->rollBack();return null;
 }
 updateAccountCredential($db,$id,$locked);
 $db->commit();
 $current['password_hash']=$locked;
 return $current;
}

function changeOwnPassword(PDO $db,array $config,int $id,array $body): array {
 limitRate($db,'change-password',10,$id);
 $old=$body['current_password'] ?? null;$new=$body['new_password'] ?? null;
 if(!is_string($new)||str_contains($new,"\0")||strlen($new)>72||preg_match_all('/./us',$new)<6)
  problem('Новый пароль должен содержать не менее 6 символов и не более 72 байт.');
 if(!is_string($old)||strlen($old)>72||str_contains($old,"\0"))problem('Проверьте текущий пароль.');
 if($new!==($body['confirmation'] ?? null))problem('Новые пароли не совпадают.');
 if($old===$new)problem('Новый пароль должен отличаться от текущего.');
 $db->beginTransaction();
 $user=activeAccount($db,$id,true);
 if(!password_verify($old,$user['password_hash']))problem('Неверный текущий пароль.');
 $user['password_hash']=password_hash($new,PASSWORD_DEFAULT);
 updateAccountCredential($db,$id,$user['password_hash']);
 $db->commit();
 $remember=rememberParts()!==null;
 forgetRemember($db,$config);
 establishAccountSession($db,$config,$user,$remember);
 unset($_SESSION['recommend_change']);
 return ['ok'=>true,'csrf'=>$_SESSION['csrf']];
}
