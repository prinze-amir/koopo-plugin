<?php
if ( PHP_SAPI !== 'cli' ) { http_response_code( 404 ); exit; }
require dirname(__DIR__) . '/includes/geodir-bunny-video/class-koopo-geodir-video-inventory.php';
$rows = json_decode( stream_get_contents( STDIN ), true, 512, JSON_THROW_ON_ERROR );
echo json_encode( Koopo_Geodir_Video_Inventory::analyze( $rows ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR );
