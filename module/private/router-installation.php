<?php
declare(strict_types=1);

function routerInstallationRates(): array {
 return ['lifetime'=>14000,'monthly'=>11000,'monthly_fee'=>null,'first_month_included'=>false];
}
function routerTravelFee(int $km): int {
 return match(true){
  $km===0=>0,
  $km<=10=>1500,
  $km<=25=>3000,
  $km<=50=>4500,
  default=>4500+100*($km-50)
 };
}
function resolveInstallationAddress(array $config,string $address): array {
 $token=trim($config['dadata_token'] ?? '');
 $secret=trim($config['dadata_secret'] ?? '');
 if($token===''||$secret===''||!function_exists('curl_init'))
  problem('Расчёт выезда пока недоступен. Напишите в поддержку для уточнения стоимости.',503);
 $ch=curl_init('https://cleaner.dadata.ru/api/v1/clean/address');
 curl_setopt_array($ch,[
  CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>10,
  CURLOPT_HTTPHEADER=>['Content-Type: application/json','Accept: application/json','Authorization: Token '.$token,'X-Secret: '.$secret],
  CURLOPT_POSTFIELDS=>json_encode([$address],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)
 ]);
 $body=curl_exec($ch);$status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
 if(!is_string($body)||$status!==200)
  problem('Не удалось проверить адрес. Попробуйте позже или напишите в поддержку.',503);
 $items=json_decode($body,true);
 if(!is_array($items[0] ?? null))problem('Не удалось определить адрес. Уточните город, улицу и дом.',422);
 return $items[0];
}
function installationDistance(array $result): int {
 if(!in_array($result['qc'] ?? null,[0,'0'],true)||
    !in_array($result['qc_geo'] ?? null,[0,1,'0','1'],true)||
    empty($result['house'])||empty($result['result']))
  problem('Уточните населённый пункт, улицу и номер дома. Если дом не найден, напишите в поддержку.',422);
 if(($result['beltway_hit'] ?? '')==='IN_MKAD')return 0;
 $distance=$result['beltway_distance'] ?? null;
 if(($result['beltway_hit'] ?? '')!=='OUT_MKAD'||!is_numeric($distance)||(float)$distance<0||(float)$distance>500)
  problem('Не удалось определить расстояние до МКАД. Проверьте адрес в Москве или Московской области.',422);
 return max(1,(int)ceil((float)$distance));
}
function quoteRouterInstallation(PDO $db,array $config,array $body): array {
 limitRate($db,'installation-quote',12);
 $address=field($body,'address',1000);
 if(preg_match_all('/./us',$address)<6||!preg_match('/[0-9]/',$address))problem('Введите населённый пункт, улицу и номер дома.');
 $result=resolveInstallationAddress($config,$address);
 $km=installationDistance($result);
 $formatted=trim($result['result']);
 if(preg_match_all('/./us',$formatted)>500)problem('Уточните адрес без дополнительных комментариев.');
 $fee=routerTravelFee($km);$rates=routerInstallationRates();
 $quote=['id'=>bin2hex(random_bytes(16)),'address'=>$formatted,'distance_km'=>$km,'travel_fee'=>$fee,
   'rates'=>$rates,'lifetime'=>$rates['lifetime']+$fee,'monthly'=>$rates['monthly']+$fee,'expires'=>time()+1800];
 $_SESSION['installation_quote']=$quote;
 return $quote;
}
function currentInstallationQuote(): ?array {
 $quote=$_SESSION['installation_quote'] ?? null;
 if(!$quote||$quote['expires']<=time()){unset($_SESSION['installation_quote']);return null;}
 return $quote;
}
function createInstallationOrder(PDO $db,int $userId,array $body): array {
 $quote=currentInstallationQuote();$plan=$body['plan'] ?? null;
 if(!$quote||!is_string($body['quote_id'] ?? null)||!hash_equals($quote['id'],$body['quote_id']))
  problem('Расчёт устарел. Рассчитайте стоимость выезда ещё раз.',409);
 if(!in_array($plan,['monthly','lifetime'],true))problem('Выберите вариант подключения роутера.');
 $rates=routerInstallationRates();
 if($rates!==$quote['rates']||routerTravelFee($quote['distance_km'])!==$quote['travel_fee'])problem('Стоимость изменилась. Повторите расчёт.',409);
 $amount=$quote[$plan];$id=bin2hex(random_bytes(16));
 $db->beginTransaction();activeAccount($db,$userId,true);
 if(query($db,"SELECT id FROM internet_orders WHERE user_id=? AND status IN ('created','submitted') LIMIT 1",[$userId])->fetch())
  problem('У вас уже есть незавершённая заявка. Откройте её в списке.',409);
 query($db,'INSERT INTO internet_orders(id,user_id,plan,devices,amount) VALUES (?,?,?,1,?)',[$id,$userId,$plan,$amount]);
 query($db,'INSERT INTO internet_router_installations(order_id,address,distance_km,travel_fee,base_price,monthly_fee,first_month_included) VALUES (?,?,?,?,?,?,?)',
  [$id,$quote['address'],$quote['distance_km'],$quote['travel_fee'],$rates[$plan],$plan==='monthly'?$rates['monthly_fee']:null,(int)($plan==='monthly'&&$rates['first_month_included'])]);
 $db->commit();unset($_SESSION['installation_quote']);
 return ['id'=>$id,'amount'=>$amount,'purpose'=>'router'];
}
function installationOrders(PDO $db,array $ids): array {
 if(!$ids)return [];
 $marks=implode(',',array_fill(0,count($ids),'?'));
 try {
  $rows=query($db,"SELECT order_id,address,distance_km,travel_fee,base_price,monthly_fee,first_month_included FROM internet_router_installations WHERE order_id IN ($marks)",$ids)->fetchAll();
  return array_column($rows,null,'order_id');
 }catch(PDOException $e){if($e->getCode()==='42S02')return [];throw $e;}
}
