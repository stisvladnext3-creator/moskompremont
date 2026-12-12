<?php
declare(strict_types=1);

/** Global figures: never limited by the directory's search, filters or page. */
function clientDirectoryOverview(PDO $db): array {
 subscriptionTermsReady($db);
 $active=authTablesReady($db)?' WHERE NOT EXISTS (SELECT 1 FROM internet_auth_state a WHERE a.user_id=u.id AND a.deleted_at IS NOT NULL)':'';
 $rows=query($db,"SELECT u.id,COALESCE(s.total,0) AS subscriptions,COALESCE(s.monthly,0) AS monthly,
  COALESCE(s.active_monthly,0) AS active_monthly,COALESCE(s.expiring,0) AS expiring,
  COALESCE(s.expired,0) AS expired,COALESCE(k.total,0) AS router_keys
  FROM internet_users u
  LEFT JOIN (SELECT s.user_id,COUNT(*) AS total,
   SUM(CASE WHEN t.kind='fixed' THEN 1 ELSE 0 END) AS monthly,
   SUM(CASE WHEN t.kind='fixed' AND t.expires_at>UTC_TIMESTAMP() THEN 1 ELSE 0 END) AS active_monthly,
   SUM(CASE WHEN t.kind='fixed' AND t.expires_at>UTC_TIMESTAMP() AND t.expires_at<=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 7 DAY) THEN 1 ELSE 0 END) AS expiring,
   SUM(CASE WHEN t.kind='fixed' AND t.expires_at<=UTC_TIMESTAMP() THEN 1 ELSE 0 END) AS expired
   FROM internet_subscriptions s LEFT JOIN internet_subscription_terms t ON t.subscription_id=s.id
   WHERE s.user_id IS NOT NULL GROUP BY s.user_id) s ON s.user_id=u.id
  LEFT JOIN (SELECT user_id,COUNT(*) AS total FROM internet_router_keys WHERE user_id IS NOT NULL GROUP BY user_id) k ON k.user_id=u.id".$active)->fetchAll();
 $summary=['total_clients'=>count($rows),'monthly_clients'=>0,'router_clients'=>0,'both_clients'=>0,
  'active_monthly_subscriptions'=>0,'expiring_subscriptions'=>0,'expired_subscriptions'=>0,
  'estimated_monthly_revenue'=>0,'expiring_days'=>7,'generated_at'=>gmdate('Y-m-d H:i:s')];
 foreach($rows as $row){
  $subscriptions=(int)$row['subscriptions'];$routers=(int)$row['router_keys'];$activeMonthly=(int)$row['active_monthly'];
  $summary['monthly_clients']+=(int)((int)$row['monthly']>0);
  $summary['router_clients']+=(int)($routers>0);$summary['both_clients']+=(int)($routers>0&&$subscriptions>0);
  $summary['active_monthly_subscriptions']+=$activeMonthly;
  $summary['expiring_subscriptions']+=(int)$row['expiring'];$summary['expired_subscriptions']+=(int)$row['expired'];
  $summary['estimated_monthly_revenue']+=$activeMonthly*subscriptionUnitPrice('monthly',max(1,$subscriptions));
 }
 foreach(['expiring'=>"t.expires_at>UTC_TIMESTAMP() AND t.expires_at<=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 7 DAY)",
  'expired'=>'t.expires_at<=UTC_TIMESTAMP()'] as $name=>$condition){
  $summary[$name.'_preview']=query($db,"SELECT s.id,s.name,s.user_id,t.expires_at,u.first_name,u.last_name,u.email
   FROM internet_subscriptions s JOIN internet_subscription_terms t ON t.subscription_id=s.id
   JOIN internet_users u ON u.id=s.user_id WHERE t.kind='fixed' AND ".$condition.
   ($active!==''?' AND '.substr($active,7):'').
   ' ORDER BY t.expires_at '.($name==='expired'?'DESC':'ASC').',s.id LIMIT 8')->fetchAll();
 }
 return $summary;
}

