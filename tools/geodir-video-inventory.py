"""Read-only LOCAL inventory. No WordPress bootstrap, provider client, or apply mode."""
import argparse, datetime, hashlib, json, pathlib, subprocess
from urllib.parse import urlparse
ROOT=pathlib.Path(__file__).resolve().parent
DB='u426708099_W2wJi'
def read(sql):
    query='SET TRANSACTION READ ONLY; START TRANSACTION;\n'+sql+'\nCOMMIT;'
    result=subprocess.run(['docker','exec','-i','koopo_db','sh','-c',f'mariadb -uroot -p"$MYSQL_ROOT_PASSWORD" --default-character-set=utf8mb4 --raw -N {DB}'],input=query,text=True,capture_output=True,check=True)
    return [json.loads(line) for line in result.stdout.splitlines() if line.strip()]
def snapshot():
    queries=[
        "SELECT JSON_OBJECT('kind','option','name',option_name,'value',option_value) FROM wp_options WHERE option_name IN ('home','koopo_video_geodir_publication_enabled','koopo_video_bunny_library_id') ORDER BY option_name;",
        "SELECT JSON_OBJECT('kind','field','id',id,'post_type',post_type,'name',htmlvar_name,'title',frontend_title,'description',frontend_desc,'active',is_active) FROM wp_geodir_custom_fields WHERE htmlvar_name IN ('video','koopo_bunny_videos') ORDER BY id;",
        "SELECT JSON_OBJECT('kind','listing','meta_id',pm.meta_id,'post_id',pm.post_id,'post_type',p.post_type,'post_status',p.post_status,'post_title',p.post_title,'post_author',p.post_author,'password_protected',IF(p.post_password<>'',1,0),'raw_hex',HEX(pm.meta_value)) FROM wp_postmeta pm LEFT JOIN wp_posts p ON p.ID=pm.post_id WHERE pm.meta_key='_koopo_geodir_bunny_videos' ORDER BY pm.meta_id;",
        "SELECT JSON_OBJECT('kind','canonical','id',ID,'post_status',post_status,'post_author',post_author) FROM wp_posts WHERE post_type='koopo_video' ORDER BY ID;",
        "SELECT JSON_OBJECT('kind','canonical_meta','post_id',m.post_id,'key',m.meta_key,'value',m.meta_value) FROM wp_postmeta m JOIN wp_posts p ON p.ID=m.post_id WHERE p.post_type='koopo_video' AND m.meta_key IN ('_koopo_video_provider','_koopo_video_provider_id','_koopo_video_upload_origin','_koopo_video_source_post_id','_koopo_video_source_post_type','_koopo_video_status','_koopo_video_visibility','_koopo_video_bp_activity_id') ORDER BY m.meta_id;",
        "SELECT JSON_OBJECT('kind','attachment_meta','post_id',post_id,'key',meta_key,'value',meta_value) FROM wp_postmeta WHERE meta_key IN ('koopo_bbmu_bunny_stream_video_id','koopo_bbmu_bunny_stream_library_id') ORDER BY meta_id;",
        "SELECT JSON_OBJECT('kind','activity','id',id,'video_id',item_id) FROM wp_bp_activity WHERE type='new_koopo_video' ORDER BY id;",
        "SELECT JSON_OBJECT('kind','user','id',ID) FROM wp_users ORDER BY ID;",
    ]
    columns=read("SELECT JSON_OBJECT('kind','column','table',TABLE_NAME,'name',COLUMN_NAME) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('wp_geodir_gd_place_detail','wp_geodir_gd_event_detail','wp_koopo_video_source_search');")
    present={(row['table'],row['name']) for row in columns}
    for post_type in ['gd_place','gd_event']:
        table='wp_geodir_'+post_type+'_detail'
        if (table,'video') in present:
            queries.append(f"SELECT JSON_OBJECT('kind','external','post_id',d.post_id,'post_type',p.post_type,'post_status',p.post_status,'stored_characters',CHAR_LENGTH(d.video)) FROM {table} d JOIN wp_posts p ON p.ID=d.post_id WHERE TRIM(COALESCE(d.video,''))<>'' ORDER BY d.post_id;")
    if ('wp_koopo_video_source_search','video_id') in present:
        queries.append("SELECT JSON_OBJECT('kind','discovery','video_id',video_id,'source_id',source_id,'eligible',eligible) FROM wp_koopo_video_source_search ORDER BY video_id;")
    return read('\n'.join(queries))
def fingerprint(rows):
    return hashlib.sha256(json.dumps(rows,sort_keys=True,ensure_ascii=False).encode()).hexdigest()
def main():
    parser=argparse.ArgumentParser(description=__doc__);parser.add_argument('--output',required=True);args=parser.parse_args()
    before=snapshot()
    home=next((row['value'] for row in before if row.get('kind')=='option' and row.get('name')=='home'),'')
    if urlparse(home).hostname not in ['localhost','127.0.0.1','::1']:
        raise SystemExit('Refusing inventory: database does not identify a local site.')
    result=subprocess.run(['php',str(ROOT/'geodir-video-inventory.php')],input=json.dumps(before),text=True,capture_output=True,check=True)
    report=json.loads(result.stdout)
    if report['publication_enabled']:
        raise SystemExit('Refusing inventory: source publication is enabled; no settings were changed.')
    after=snapshot()
    report['environment']={'site':home,'database':DB,'docker_container':'koopo_db','scope':'local_only'}
    report['generated_at_utc']=datetime.datetime.now(datetime.timezone.utc).isoformat()
    report['invariants']={'snapshot_before_sha256':fingerprint(before),'snapshot_after_sha256':fingerprint(after),'snapshot_unchanged':fingerprint(before)==fingerprint(after),'publication_off_before_and_after':report['publication_enabled'] is False and not any(row.get('kind')=='option' and row.get('name')=='koopo_video_geodir_publication_enabled' and row.get('value') in ['1','yes'] for row in after)}
    output=pathlib.Path(args.output).resolve();output.parent.mkdir(parents=True,exist_ok=True)
    output.write_text(json.dumps(report,indent=2,ensure_ascii=False)+'\n')
    print(json.dumps({'report':str(output),'summary':report['summary'],'invariants':report['invariants']},indent=2))
    if not all(report['invariants'][key] for key in ['snapshot_unchanged','publication_off_before_and_after']):
        raise SystemExit('Snapshot changed during inventory; review the report and rerun before using it.')
if __name__=='__main__':main()
