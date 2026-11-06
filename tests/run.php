<?php
/**
 * Tiny dependency-free test runner for pure-PHP units.
 *
 * Usage (no local PHP needed):
 *   docker run --rm -v "D:/Desktop/Wordpress/pagapress:/app" -w /app wordpress:cli-php8.3 php tests/run.php [filter]
 *
 * Test files: tests/unit/*Test.php, each declaring a class `<Name>Test extends PagaPress_TestCase` with public test*() methods.
 */

require __DIR__ . '/bootstrap.php';

$filter = $argv[1] ?? '';
$files  = glob( __DIR__ . '/unit/*Test.php' );
sort( $files );
foreach ( $files as $file ) {
	require_once $file;
}

$passed = 0;
$failed = array();
foreach ( get_declared_classes() as $class ) {
	if ( ! is_subclass_of( $class, 'PagaPress_TestCase' ) ) {
		continue;
	}
	foreach ( get_class_methods( $class ) as $method ) {
		if ( 0 !== strpos( $method, 'test' ) ) {
			continue;
		}
		$name = $class . '::' . $method;
		if ( $filter && false === stripos( $name, $filter ) ) {
			continue;
		}
		pagapress_test_reset();
		$case = new $class();
		try {
			if ( method_exists( $case, 'setUp' ) ) {
				$case->setUp();
			}
			$case->$method();
			$passed++;
			echo '.';
		} catch ( \Throwable $e ) {
			$failed[] = $name . ': ' . $e->getMessage() . ' @ ' . basename( $e->getFile() ) . ':' . $e->getLine();
			echo 'F';
		}
	}
}
echo "\n\n" . $passed . ' passed, ' . count( $failed ) . " failed\n";
foreach ( $failed as $f ) {
	echo '  ✗ ' . $f . "\n";
}
exit( $failed ? 1 : 0 );
