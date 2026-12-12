<?php
declare(strict_types=1);

/** The same per-device tariff shown on internet.html. Amounts are integer roubles. */
function subscriptionPrices(): array {
 return ['monthly'=>[250,225,200,175],'lifetime'=>[3000,2500,2000,1650]];
}
function subscriptionUnitPrice(string $plan,int $deviceCount): int {
 if(!in_array($plan,['monthly','lifetime'],true)||$deviceCount<1)problem('Проверьте тариф и количество устройств.');
 return subscriptionPrices()[$plan][min($deviceCount,4)-1];
}
function subscriptionPricingContext(PDO $db,int $userId): array {
 $subscriptions=(int)query($db,'SELECT COUNT(*) FROM internet_subscriptions WHERE user_id=?',[$userId])->fetchColumn();
 $routers=(int)query($db,'SELECT COUNT(*) FROM internet_router_keys WHERE user_id=?',[$userId])->fetchColumn();
 return ['rates'=>subscriptionPrices(),'subscription_count'=>$subscriptions,'router_key_count'=>$routers,
  'device_count'=>$subscriptions,'unit_price'=>subscriptionUnitPrice('monthly',max(1,$subscriptions)),
  'basis'=>'assigned_device_subscriptions'];
}

