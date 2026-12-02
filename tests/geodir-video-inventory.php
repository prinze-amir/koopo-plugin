<?php
require __DIR__.'/../includes/geodir-bunny-video/class-koopo-geodir-video-inventory.php';
function check($v,$m){if(!$v)throw new RuntimeException($m);echo "PASS $m\n";}
$guid='12345678-1234-1234-1234-123456789abc';
function row($id,$items,$type='gd_place',$status='publish'){return ['kind'=>'listing','meta_id'=>$id+100,'post_id'=>$id,'post_type'=>$type,'post_status'=>$status,'post_title'=>'Listing','post_author'=>7,'password_protected'=>0,'raw_hex'=>bin2hex(serialize($items))];}
$item=['provider'=>'bunny','provider_video_id'=>$guid,'status'=>'ready','created_by'=>7,'poster_url'=>'https://cdn.test/poster?token=secret'];
$users=[['kind'=>'user','id'=>7]];
$r=Koopo_Geodir_Video_Inventory::analyze([...$users,row(1,[$item]),row(2,[],'gd_event','auto-draft')]);
check($r['summary']['uploaded_video_entries']===1&&$r['summary']['empty_rows']===1,'inventory distinguishes media from empty metadata');
check($r['entries'][0]['action']==='candidate_requires_verification'&&!$r['publication_enabled']&&$r['provider_calls']===0&&$r['application_writes']===0,'dry run cannot publish or call providers');
check(!str_contains(json_encode($r),'token=secret')&&!str_contains(json_encode($r),'raw_hex'),'report excludes playback tokens and raw serialized payload');
$shared=Koopo_Geodir_Video_Inventory::analyze([...$users,row(1,[$item,$item]),row(3,[$item],'gd_event')]);
check($shared['summary']['shared_guid_groups']===1&&$shared['summary']['action_counts']['review_shared_asset_reference']===3,'duplicate/shared assets require review across listings and entries');
$bad=row(1,[]);$bad['raw_hex']=bin2hex('not serialized');check(Koopo_Geodir_Video_Inventory::analyze([$bad])['summary']['malformed_rows']===1,'malformed metadata is not silently treated as empty');
$object=Koopo_Geodir_Video_Inventory::decode_items(bin2hex('O:8:"stdClass":0:{}'));check($object['error']==='malformed_metadata','serialized objects rejected without instantiation');
$r=Koopo_Geodir_Video_Inventory::analyze([...$users,row(1,[$item],'gd_event','draft')]);check($r['entries'][0]['action']==='deferred_nonpublic_listing','nonpublic sources deferred');
$canonical=[['kind'=>'canonical','id'=>9,'post_status'=>'publish','post_author'=>7],['kind'=>'canonical_meta','post_id'=>9,'key'=>'_koopo_video_provider','value'=>'bunny'],['kind'=>'canonical_meta','post_id'=>9,'key'=>'_koopo_video_provider_id','value'=>$guid]];
$r=Koopo_Geodir_Video_Inventory::analyze([...$users,...$canonical,row(1,[$item])]);check($r['entries'][0]['action']==='review_existing_canonical_record','existing canonical asset is not duplicated');
$mapped=$canonical;foreach(['_koopo_video_upload_origin'=>'geodir_direct','_koopo_video_source_post_id'=>'1','_koopo_video_source_post_type'=>'gd_place'] as $key=>$value)$mapped[]=['kind'=>'canonical_meta','post_id'=>9,'key'=>$key,'value'=>$value];
$r=Koopo_Geodir_Video_Inventory::analyze([...$users,...$mapped,row(1,[array_merge($item,['video_id'=>9])])]);check($r['entries'][0]['action']==='already_associated','matching association is idempotent');
$r=Koopo_Geodir_Video_Inventory::analyze([...$users,row(1,[$item]),['kind'=>'attachment_meta','post_id'=>40,'key'=>'koopo_bbmu_bunny_stream_video_id','value'=>$guid]]);check($r['entries'][0]['action']==='review_existing_native_media','native offload reference prevents automatic duplicate admission');
$r=Koopo_Geodir_Video_Inventory::analyze([...$users,row(1,[array_merge($item,['video_id'=>999])])]);check($r['entries'][0]['action']==='review_missing_canonical_record','dangling canonical ID requires review');
$r=Koopo_Geodir_Video_Inventory::analyze([...$users,row(1,[array_merge($item,['provider'=>'external'])]),['kind'=>'external','post_type'=>'gd_place'],['kind'=>'external','post_type'=>'revision']]);check($r['entries'][0]['action']==='excluded_non_bunny_provider'&&$r['summary']['external_video_fields_excluded']['gd_place']===1&&$r['summary']['external_revision_or_orphan_rows_excluded']===1,'external links and revisions excluded');
$r=Koopo_Geodir_Video_Inventory::analyze([...$users,row(1,[array_merge($item,['created_by'=>0])])]);check($r['entries'][0]['action']==='review_missing_owner_or_uploader','missing uploader cannot be silently assigned');

$input=[...$users,row(1,[$item])];$before=serialize($input);$a=Koopo_Geodir_Video_Inventory::analyze($input);$b=Koopo_Geodir_Video_Inventory::analyze($input);check($a===$b&&serialize($input)===$before,'repeated dry runs are deterministic and do not mutate input');
