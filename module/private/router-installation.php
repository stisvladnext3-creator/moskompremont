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
function installationBuildingNumber(string $address): string {
 // Expand compact building numbers such as "4к2", including a Latin k.
 return preg_replace('/(?<=\d)\s*(?:к|k|корп(?:ус)?)\.?\s*(?=\d)/iu',', корпус ',$address);
}
// No paid standardisation for a street-only query. Never use a suggestion to set the price.
function installationAddressChoices(array $config,string $address): array {
 $token=trim($config['dadata_token'] ?? '');
 if($token===''||!function_exists('curl_init'))return [];
 $ch=curl_init('https://suggestions.dadata.ru/suggestions/api/4_1/rs/suggest/address');
 curl_setopt_array($ch,[
  CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>2,CURLOPT_TIMEOUT=>4,
  CURLOPT_HTTPHEADER=>['Content-Type: application/json','Accept: application/json','Authorization: Token '.$token],
  CURLOPT_POSTFIELDS=>json_encode(['query'=>$address,'count'=>6,
   'locations'=>[['kladr_id'=>'77'],['kladr_id'=>'50']],'to_bound'=>['value'=>'house']],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)
 ]);
 $body=curl_exec($ch);
 if(!is_string($body)||curl_getinfo($ch,CURLINFO_RESPONSE_CODE)!==200)return [];
 $items=json_decode($body,true)['suggestions'] ?? null;
 if(!is_array($items))return [];
 $choices=[];
 foreach($items as $item){
  $data=$item['data'] ?? null;
  if(empty($data['house'])||!empty($data['flat'])||!in_array(substr((string)($data['region_kladr_id'] ?? ''),0,2),['77','50'],true))continue;
  $candidate=trim((string)($item['value'] ?? ''));
  if($candidate!==''&&strlen($candidate)<=1000&&installationBuildingNumber($candidate)!==$address)$choices[]=$candidate;
 }
 return array_slice(array_values(array_unique($choices)),0,5);
}
function installationAddressReady(array $result): bool {
 return in_array($result['qc'] ?? null,[0,'0'],true)&&
  in_array($result['qc_geo'] ?? null,[0,1,'0','1'],true)&&
  !empty($result['house'])&&!empty($result['result']);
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
 if(!installationAddressReady($result)){
  if(in_array($result['qc'] ?? null,[3,'3'],true))
   problem('Нашли несколько похожих адресов. Укажите город, полное название улицы, дом и корпус.',422);
  if(empty($result['house']))problem('Не нашли номер дома. Укажите населённый пункт, улицу, дом и корпус без квартиры.',422);
  if(in_array($result['qc'] ?? null,[0,'0'],true))
   problem('Не удалось определить координаты дома. Проверьте номер дома и корпус или напишите в поддержку.',422);
  problem('Не удалось однозначно определить адрес. Начните с города или посёлка, затем укажите улицу и дом без квартиры.',422);
 }
 if(($result['beltway_hit'] ?? '')==='IN_MKAD')return 0;
 $distance=$result['beltway_distance'] ?? null;
 if(($result['beltway_hit'] ?? '')!=='OUT_MKAD'||!is_numeric($distance)||(float)$distance<0||(float)$distance>500)
  problem('Не удалось определить расстояние до МКАД. Проверьте адрес в Москве или Московской области.',422);
 return max(1,(int)ceil((float)$distance));
}
// Published installation prices for named communities. Require both the district
// and the community, never infer a tariff from an isolated street or house number.
function installationCommunity(string $address): ?array {
 $text=preg_replace('/[«»"“”]/u','',$address);
 $prefix='(?<![\p{L}\d])(?:кп|коттеджный\s+пос[её]лок)\s+';
 $places=[
  [$prefix.'александровский','красногорск(?:ий|ого|ом)?','КП Александровский, Красногорск',3000],
  [$prefix.'южные\s+оз[её]ра(?:\s*[-–—]\s*3)?','чехов(?:ский|ского|ском)?','КП Южные озёра, Чехов',4500]
 ];
 $place=null;
 foreach($places as [$name,$district,$label,$fee]){
  $pattern='/'.$name.'(?![\p{L}\d]|\s*[-–—]\s*\d)/iu';
  if(!preg_match($pattern,$text))continue;
  if($place||!preg_match('/(?<!\p{L})'.$district.'(?!\p{L})/iu',$text))
   problem('Уточните один посёлок и его городской округ. Добавьте улицу и номер дома.',422);
  $rest=preg_replace($pattern,'',$text);
  if(!preg_match('/(?:^|[\s,])(?:д(?:ом)?\.?\s*|уч(?:асток)?\.?\s*)?\d{1,5}(?:[а-яa-z]|\/\d+)?(?=[\s,]|$)/iu',$rest))
   problem('Добавьте номер дома или участка в посёлке.',422);
  $place=['name'=>$label,'fee'=>$fee];
 }
 return $place;
}
function saveInstallationQuote(string $formatted,?int $km,?array $place=null): array {
 if(preg_match_all('/./us',$formatted)>500)problem('Уточните адрес без дополнительных комментариев.');
 $fee=$place['fee'] ?? routerTravelFee($km);$rates=routerInstallationRates();
 $quote=['id'=>bin2hex(random_bytes(16)),'address'=>$formatted,'distance_km'=>$km,'travel_fee'=>$fee,
   'community'=>$place['name'] ?? null,'rates'=>$rates,'lifetime'=>$rates['lifetime']+$fee,
   'monthly'=>$rates['monthly']+$fee,'expires'=>time()+1800];
 $_SESSION['installation_quote']=$quote;
 return ['quote'=>$quote];
}
function quoteRouterInstallation(PDO $db,array $config,array $body): array {
 limitRate($db,'installation-quote',12);
 $address=field($body,'address',1000);
 if(preg_match_all('/./us',$address)<6||!preg_match('/[0-9]/',$address))problem('Введите населённый пункт, улицу и номер дома.');
 $place=installationCommunity($address);
 if($place)return saveInstallationQuote($address,null,$place);
 $address=installationBuildingNumber($address);
 if(preg_match('/^(?:ул(?:ица)?|проспект|пр-т|переулок|пер|проезд|шоссе|ш|бульвар|наб(?:ережная)?)(?:\.|\s)/iu',$address)
    && !preg_match('/(?:^|[\s,])(?:москва|г\.?|город|посёлок|поселок|село|деревня)(?:[\s,]|$)/iu',$address)){
  $choices=installationAddressChoices($config,$address);
  if($choices)return ['choices'=>$choices];
  problem('Укажите город или посёлок перед улицей. Для Москвы нажмите «Добавить Москву» и повторите расчёт.',422);
 }
 $result=resolveInstallationAddress($config,$address);
 if(!installationAddressReady($result)){
  $choices=installationAddressChoices($config,$address);
  if($choices)return ['choices'=>$choices];
 }
 $km=installationDistance($result);
 return saveInstallationQuote(trim($result['result']),$km);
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
 if($quote['distance_km']===null){
  $place=installationCommunity($quote['address']);
  if(!$place||($body['confirmed_community'] ?? null)!==$place['name'])problem('Подтвердите посёлок и адрес установки.',422);
  $fee=$place['fee'];
 }else $fee=routerTravelFee($quote['distance_km']);
 if($rates!==$quote['rates']||$fee!==$quote['travel_fee'])problem('Стоимость изменилась. Повторите расчёт.',409);
 $amount=$quote[$plan];$id=bin2hex(random_bytes(16));
 $db->beginTransaction();activeAccount($db,$userId,true);
 if(query($db,"SELECT id FROM internet_orders WHERE user_id=? AND status IN ('created','submitted') LIMIT 1",[$userId])->fetch())
  problem('У вас уже есть незавершённая заявка. Откройте её в списке.',409);
 query($db,'INSERT INTO internet_orders(id,user_id,plan,devices,amount) VALUES (?,?,?,1,?)',[$id,$userId,$plan,$amount]);
 query($db,'INSERT INTO internet_router_installations(order_id,address,distance_km,travel_fee,base_price,monthly_fee,first_month_included) VALUES (?,?,?,?,?,?,?)',
  [$id,$quote['address'],$quote['distance_km'] ?? 0,$quote['travel_fee'],$rates[$plan],$plan==='monthly'?$rates['monthly_fee']:null,(int)($plan==='monthly'&&$rates['first_month_included'])]);
 $db->commit();unset($_SESSION['installation_quote']);
 return ['id'=>$id,'amount'=>$amount,'purpose'=>'router'];
}
function installationOrders(PDO $db,array $ids): array {
 if(!$ids)return [];
 $marks=implode(',',array_fill(0,count($ids),'?'));
 try {
  $rows=query($db,"SELECT order_id,address,distance_km,travel_fee,base_price,monthly_fee,first_month_included FROM internet_router_installations WHERE order_id IN ($marks)",$ids)->fetchAll();
  // Migration 013 uses a non-null distance. Only a fixed fee has zero km and positive travel cost.
  foreach($rows as $i=>$row){
   if((int)$row['distance_km']===0&&(int)$row['travel_fee']>0)$rows[$i]['distance_km']=null;
  }
  return array_column($rows,null,'order_id');
 }catch(PDOException $e){if($e->getCode()==='42S02')return [];throw $e;}
}
