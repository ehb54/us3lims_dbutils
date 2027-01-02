<?php

function check( $ok, $what, $detail = "" ) {
    global $failures;
    echo ( $ok ? "ok   " : "FAIL " ) . $what . "\n";
    if ( !$ok ) {
        $failures++;
        if ( $detail != "" ) {
            echo "       " . str_replace( "\n", "\n       ", rtrim( $detail ) ) . "\n";
        }
    }
}
function report( $status, $msg ) {
    global $reports;
    $reports[] = [ $status, $msg ];
}
function reason( $text ) {
    return trim( (string) $text );
}
function reports_with( $status ) {
    global $reports;
    return array_values( array_filter( $reports, function ( $r ) use ( $status ) { return $r[ 0 ] === $status; } ) );
}
function report_text() {
    global $reports;
    return implode( "\n", array_map( function ( $r ) { return "[{$r[0]}] {$r[1]}"; }, $reports ) );
}
function must( $h, $sql ) {
    $r = mysqli_query( $h, $sql );
    if ( !$r ) {
        echo "SETUP FAILED: " . substr( $sql, 0, 300 ) . ": " . mysqli_error( $h ) . "\n";
        exit( 2 );
    }
    return $r;
}
function sh( $cmd ) {
    exec( "( $cmd ) 2>&1", $out, $rc );
    if ( $rc !== 0 ) {
        echo "SETUP FAILED: $cmd\n" . implode( "\n", $out ) . "\n";
        exit( 2 );
    }
}
