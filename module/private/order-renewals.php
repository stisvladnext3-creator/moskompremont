<?php
declare(strict_types=1);

function orderRenewalsReady(PDO $db): void {
 try {query($db,'SELECT order_id FROM internet_order_renewals LIMIT 0');}
 catch(PDOException $e){if($e->getCode()==='42S02')problem('Продление пока недоступно. Обратитесь в поддержку.',503);throw $e;}
}
function batchOrderRenewalsReady(PDO $db): bool {
 static $cache=[];$key=spl_object_id($db);if(array_key_exists($key,$cache))return $cache[$key];
 try {query($db,'SELECT order_id FROM internet_order_renewal_items LIMIT 0');return $cache[$key]=true;}
 catch(PDOException $e){if($e->getCode()==='42S02')return $cache[$key]=false;throw $e;}
}
function orderRenewalItems(PDO $db,string $orderId,bool $lock=false): array {
 $suffix=$lock?' FOR UPDATE':'';
 if(batchOrderRenewalsReady($db)){
  $items=query($db,'SELECT subscription_id,subscription_name,pricing_device_count,unit_price,applied_at,previous_expires_at,new_expires_at FROM internet_order_renewal_items WHERE order_id=? ORDER BY subscription_id,subscription_name'.$suffix,[$orderId])->fetchAll();
  if($items)return $items;
 }
 try {$row=query($db,'SELECT subscription_id,subscription_name,applied_at,previous_expires_at,new_expires_at FROM internet_order_renewals WHERE order_id=?'.$suffix,[$orderId])->fetch();return $row?[$row]:[];}
 catch(PDOException $e){if($e->getCode()==='42S02')return [];throw $e;}
}
function orderRenewal(PDO $db,string $orderId,bool $lock=false): ?array {
 $items=orderRenewalItems($db,$orderId,$lock);return $items?$items[0]+['items'=>$items]:null;
}
/** Old clients may send a single ID; all IDs and prices are checked on the server. */
function orderRenewalIds(array $body,string $plan): array {
 $ids=$body['renewal_subscription_ids'] ?? null;$legacy=$body['renewal_subscription_id'] ?? null;
 if($ids!==null&&$legacy!==null)problem('Выберите один способ указания подписок для продления.');
 if($ids===null)$ids=$legacy===null?[]:[$legacy];
 if(!is_array($ids)||!array_is_list($ids)||count($ids)>100)problem('Для продления выберите от 1 до 100 подписок.');
 foreach($ids as $id)if(!is_int($id)||$id<1)problem('Выберите подписки для продления.');
 if(count(array_unique($ids))!==count($ids))problem('Одна подписка не может повторяться в заявке.');
 if($ids&&$plan!=='monthly')problem('Для продления требуется помесячный тариф.');
 sort($ids,SORT_NUMERIC);return $ids;
}
function createOrderRenewals(PDO $db,string $orderId,array $subscriptions,array $pricing): void {
 $first=$subscriptions[0];
 query($db,'INSERT INTO internet_order_renewals(order_id,subscription_id,subscription_name) VALUES (?,?,?)',[$orderId,$first['id'],$first['name']]);
 if(batchOrderRenewalsReady($db))foreach($subscriptions as $sub){
  query($db,'INSERT INTO internet_order_renewal_items(order_id,subscription_id,subscription_name,pricing_device_count,unit_price) VALUES (?,?,?,?,?)',[$orderId,$sub['id'],$sub['name'],$pricing['device_count'],$pricing['unit_price']]);
 }
}
function renewalSubscription(PDO $db,int $subscriptionId,int $userId): array {
 $sub=query($db,'SELECT id,name,user_id FROM internet_subscriptions WHERE id=? FOR UPDATE',[$subscriptionId])->fetch();
 if(!$sub||(int)$sub['user_id']!==$userId)problem('Подписка больше не закреплена за этим клиентом. Обновите список или обратитесь в поддержку.',409);
 $term=query($db,'SELECT kind,expires_at FROM internet_subscription_terms WHERE subscription_id=? FOR UPDATE',[$subscriptionId])->fetch();
 if($term&&$term['kind']==='lifetime')problem('Бессрочная подписка не требует продления.',409);
 return $sub+['current_expires_at'=>$term['expires_at'] ?? null];
}
function applyOrderRenewal(PDO $db,array $order,int $adminId): bool {
 // The caller holds the order lock. Dates, payment status, history and notice
 // commit together, so retries and concurrent confirmations cannot add time twice.
 $items=orderRenewalItems($db,$order['id'],true);if(!$items)return false;
 if($order['plan']!=='monthly')problem('Для продления требуется помесячный тариф.',409);
 activeAccount($db,(int)$order['user_id'],true);
 $subscriptions=[];
 // Validate and lock every chosen resource before changing any date.
 foreach($items as $item){
  if($item['applied_at']!==null)problem('Продление по этой заявке уже выполнено.',409);
  if($item['subscription_id']===null)problem('Одна из подписок для продления удалена. Свяжитесь с клиентом перед подтверждением оплаты.',409);
  $subscriptions[]=renewalSubscription($db,(int)$item['subscription_id'],(int)$order['user_id']);
 }
 $months=orderMonths($db,$order['id']);$notice=[];
 foreach($subscriptions as $n=>$sub){
  extendSubscriptionTerm($db,(int)$sub['id'],$months,$adminId);
  $end=query($db,'SELECT expires_at FROM internet_subscription_terms WHERE subscription_id=?',[$sub['id']])->fetchColumn();
  query($db,'INSERT INTO internet_order_subscriptions(order_id,subscription_id,issued_by) VALUES (?,?,?)',[$order['id'],$sub['id'],$adminId]);
  if(batchOrderRenewalsReady($db))query($db,'UPDATE internet_order_renewal_items SET applied_at=CURRENT_TIMESTAMP,previous_expires_at=?,new_expires_at=?,renewed_by=? WHERE order_id=? AND subscription_id=?',[$sub['current_expires_at'],$end,$adminId,$order['id'],$sub['id']]);
  // Preserve the legacy first-item record for existing integrations/history.
  query($db,'UPDATE internet_order_renewals SET applied_at=CURRENT_TIMESTAMP,previous_expires_at=?,new_expires_at=?,renewed_by=? WHERE order_id=? AND subscription_id=?',[$sub['current_expires_at'],$end,$adminId,$order['id'],$sub['id']]);
  $local=(new DateTimeImmutable((string)$end,new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Europe/Moscow'))->format('d.m.Y H:i');
  $notice[]='«'.$items[$n]['subscription_name'].'» — до '.$local;
 }
 notifyClient($db,(int)$order['user_id'],'subscription-renewed:'.$order['id'],'subscription_renewed',count($subscriptions)===1?'Подписка продлена':'Подписки продлены','Оплата подтверждена. Срок добавлен на '.$months." мес.\n".implode("\n",$notice),'subscriptions');
 return true;
}
