<?php

/**
 * AWS extension for MediaWiki.
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License along
 * with this program; if not, write to the Free Software Foundation, Inc.,
 * 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301, USA.
 * http://www.gnu.org/copyleft/gpl.html
 *
 * @file
 */

use Aws\Api\DateTimeResult;
use Aws\Command;
use Aws\Exception\AwsException;
use Aws\Handler\GuzzleV6\GuzzleHandler;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler as GuzzleMockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Psr\Log\NullLogger;
use Wikimedia\ObjectCache\CachedBagOStuff;
use Wikimedia\ObjectCache\HashBagOStuff;
use Wikimedia\ObjectCache\WANObjectCache;
use Wikimedia\TestingAccessWrapper;

/**
 * Unit tests for AmazonS3FileBackend stat caching, error handling, WAN invalidation,
 * and 3-state fail-closed container security probing.
 *
 * @group FileRepo
 * @group FileBackend
 * @group TestsWithNoNeedForAwsCredentials
 * @covers AmazonS3FileBackend
 */
class AmazonS3FileBackendStatAndSecurityTest extends MediaWikiIntegrationTestCase {
	/** @var array<int,string> */
	private $capturedWarnings = [];

	/** @var bool */
	private $warningHandlerInstalled = false;

	protected function setUp(): void {
		parent::setUp();
		$this->capturedWarnings = [];
		set_error_handler( function ( int $errno, string $errstr ): bool {
			if ( $errno === E_USER_WARNING ) {
				$this->capturedWarnings[] = $errstr;
				return true;
			}
			return false;
		}, E_USER_WARNING );
		$this->warningHandlerInstalled = true;
	}

	protected function tearDown(): void {
		if ( $this->warningHandlerInstalled ) {
			restore_error_handler();
			$this->warningHandlerInstalled = false;
		}
		parent::tearDown();
	}

	/**
	 * @param string $commandName
	 * @param array $commandArgs
	 * @param int|null $statusCode
	 * @param string|null $awsErrorCode
	 * @param string $message
	 * @return S3Exception
	 */
	private function makeS3Exception(
		string $commandName,
		array $commandArgs,
		?int $statusCode,
		?string $awsErrorCode,
		string $message = 'Simulated S3 error'
	): S3Exception {
		$command = new Command( $commandName, $commandArgs );
		$context = [];
		if ( $statusCode !== null ) {
			$context['response'] = new Response( $statusCode );
		}
		if ( $awsErrorCode !== null ) {
			$context['code'] = $awsErrorCode;
		}
		return new S3Exception( $message, $command, $context );
	}

	/**
	 * @param string $commandName
	 * @param array $commandArgs
	 * @param int|null $statusCode
	 * @param string|null $awsErrorCode
	 * @param string $message
	 * @return AwsException
	 */
	private function makeAwsException(
		string $commandName,
		array $commandArgs,
		?int $statusCode,
		?string $awsErrorCode,
		string $message = 'Simulated AWS error'
	): AwsException {
		$command = new Command( $commandName, $commandArgs );
		$context = [];
		if ( $statusCode !== null ) {
			$context['response'] = new Response( $statusCode );
		}
		if ( $awsErrorCode !== null ) {
			$context['code'] = $awsErrorCode;
		}
		return new AwsException( $message, $command, $context );
	}

	/**
	 * @param string $message
	 * @return ConnectException
	 */
	private function makeConnectException( string $message = 'Connection timed out' ): ConnectException {
		return new ConnectException( $message, new Request( 'HEAD', 'https://s3.example.test/key' ) );
	}

	/**
	 * @param MockHandler $mock
	 * @param HashBagOStuff $statCache
	 * @param HashBagOStuff $securityBacking
	 * @param WANObjectCache|null $wanCache
	 * @return TestingAccessWrapper
	 */
	private function makeBackend(
		MockHandler $mock,
		HashBagOStuff $statCache,
		HashBagOStuff $securityBacking,
		?WANObjectCache $wanCache = null
	): TestingAccessWrapper {
		$client = new S3Client( [
			'version' => '2006-03-01',
			'region' => 'us-east-1',
			'credentials' => [ 'key' => 'test', 'secret' => 'test' ],
			'retries' => 0,
			'handler' => $mock,
		] );

		$config = [
			'name' => 'AmazonS3',
			'wikiId' => 'testwiki',
			'domainId' => 'testwiki',
			'lockManager' => new NullLockManager( [] ),
			'containerPaths' => [
				'testwiki-local-public' => 'test-bucket',
				'testwiki-local-deleted' => 'test-bucket/deleted',
			],
			'awsRegion' => 'us-east-1',
			'awsKey' => 'test',
			'awsSecret' => 'test',
			'privateWiki' => false,
			'useACL' => true,
			'logger' => new NullLogger(),
		];
		if ( $wanCache !== null ) {
			$config['wanCache'] = $wanCache;
		}

		$backend = new AmazonS3FileBackend( $config );

		$wrapper = TestingAccessWrapper::newFromObject( $backend );
		$wrapper->client = $client;
		$wrapper->statCache = $statCache;
		$wrapper->containerSecurityCache = new CachedBagOStuff( $securityBacking );

		return $wrapper;
	}

	/**
	 * @covers AmazonS3FileBackend::statUncached
	 * @covers AmazonS3FileBackend::doGetFileStat
	 * @covers AmazonS3FileBackend::isMissingObjectException
	 */
	public function testNonMissingErrorsReturnNullAndDoNotPoisonCache() {
		$src = 'mwstore://AmazonS3/local-public/a/ab/Transient.png';
		$args = [ 'Bucket' => 'test-bucket', 'Key' => 'a/ab/Transient.png' ];
		$mock = new MockHandler( [
			$this->makeS3Exception( 'HeadObject', $args, 503, 'ServiceUnavailable', 'HTTP 503' ),
			$this->makeS3Exception( 'HeadObject', $args, 403, 'AccessDenied', 'HTTP 403' ),
			$this->makeS3Exception( 'HeadObject', $args, 403, null, 'HTTP 403 empty body' ),
			$this->makeS3Exception( 'HeadObject', $args, 400, 'BadRequest', 'HTTP 400' ),
			$this->makeS3Exception( 'HeadObject', $args, 429, 'TooManyRequests', 'HTTP 429' ),
			$this->makeS3Exception( 'HeadObject', $args, 404, 'NoSuchBucket', 'NoSuchBucket' ),
			$this->makeS3Exception(
				'HeadObject',
				$args,
				404,
				'SymlinkTargetNotExist',
				'Aliyun OSS SymlinkTargetNotExist'
			),
			$this->makeAwsException( 'HeadObject', $args, 500, 'InternalError', 'Base AwsException' ),
			$this->makeConnectException( 'cURL error 28: Operation timed out' ),
			new Result( [
				'LastModified' => DateTimeResult::fromISO8601( '2026-01-02T03:04:05Z' ),
				'ContentLength' => 1234,
				'ETag' => '"etag-uppercase"',
				'Metadata' => [ 'sha1base36' => 'sha1v1' ],
			] ),
		] );

		$statCache = new HashBagOStuff();
		$backend = $this->makeBackend( $mock, $statCache, new HashBagOStuff() );
		$cacheKey = $backend->getStatCacheKey( $src );

		for ( $i = 0; $i < 9; $i++ ) {
			$this->assertNull( $backend->getFileStat( [ 'src' => $src ] ), "Case #$i must return null" );
			$this->assertFalse( $statCache->get( $cacheKey ), "Case #$i must not write to statCache" );
		}
		// NoSuchBucket suppresses trigger_error under MW_PHPUNIT_TEST, so 8 warnings expected
		$this->assertCount( 8, $this->capturedWarnings );

		$recovered = $backend->getFileStat( [ 'src' => $src, 'latest' => false ] );
		$this->assertIsArray( $recovered );
		$this->assertSame( 1234, $recovered['size'] );
		$this->assertSame( '"etag-uppercase"', $recovered['etag'] );
		$this->assertSame( 'sha1v1', $recovered['sha1'] );
		$this->assertIsArray( $statCache->get( $cacheKey ) );
	}

	/**
	 * @covers AmazonS3FileBackend::statUncached
	 * @covers AmazonS3FileBackend::doGetFileStat
	 * @covers AmazonS3FileBackend::isMissingObjectException
	 */
	public function testNotFoundCachesShortTtlAndLatestBypassesCache() {
		$src = 'mwstore://AmazonS3/local-public/c/cd/Missing.png';
		$mock = new MockHandler( [
			$this->makeS3Exception(
				'HeadObject',
				[ 'Bucket' => 'test-bucket', 'Key' => 'c/cd/Missing.png' ],
				404,
				'NotFound',
				'NotFound'
			),
			new Result( [
				'LastModified' => DateTimeResult::fromISO8601( '2026-02-03T04:05:06Z' ),
				'ContentLength' => 999,
				'ETag' => '"etag-new"',
				'Metadata' => [ 'sha1base36' => 'sha1new' ],
			] ),
		] );

		$now = 1000.0;
		$statCache = new HashBagOStuff();
		$statCache->setMockTime( $now );
		$backend = $this->makeBackend( $mock, $statCache, new HashBagOStuff() );
		$cacheKey = $backend->getStatCacheKey( $src );

		$this->assertFalse( $backend->getFileStat( [ 'src' => $src ] ) );
		$this->assertSame( [], $this->capturedWarnings, '404/NotFound must not log warnings' );
		$this->assertSame( 0, $statCache->get( $cacheKey ) );

		// Cached negative stat is served when latest=false within 60s TTL
		$now = 1030.0;
		$backend->clearCache( [ $src ] );
		$this->assertFalse( $backend->getFileStat( [ 'src' => $src, 'latest' => false ] ) );
		$this->assertSame( 1, $mock->count(), 'Negative cache hit should not call S3' );

		// latest=true bypasses negative cache and fetches newly created object
		$fresh = $backend->getFileStat( [ 'src' => $src, 'latest' => true ] );
		$this->assertIsArray( $fresh );
		$this->assertSame( 999, $fresh['size'] );
		$this->assertSame( 'sha1new', $fresh['sha1'] );
		$this->assertIsArray( $statCache->get( $cacheKey ) );
	}

	/**
	 * @covers AmazonS3FileBackend::statUncached
	 * @covers AmazonS3FileBackend::doGetFileStat
	 */
	public function testNotFoundNegativeCacheExpiresAfterShortTtl() {
		$src = 'mwstore://AmazonS3/local-public/c/cd/Expiring.png';
		$mock = new MockHandler( [
			$this->makeS3Exception(
				'HeadObject',
				[ 'Bucket' => 'test-bucket', 'Key' => 'c/cd/Expiring.png' ],
				404,
				'NoSuchKey',
				'NoSuchKey'
			),
			new Result( [
				'LastModified' => DateTimeResult::fromISO8601( '2026-02-03T04:05:06Z' ),
				'ContentLength' => 42,
				'ETag' => '"etag-42"',
				'Metadata' => [ 'sha1base36' => 'sha142' ],
			] ),
		] );

		$now = 2000.0;
		$statCache = new HashBagOStuff();
		$statCache->setMockTime( $now );
		$backend = $this->makeBackend( $mock, $statCache, new HashBagOStuff() );

		$this->assertFalse( $backend->getFileStat( [ 'src' => $src ] ) );

		// Advance past 60s negative TTL
		$now = 2061.0;
		$backend->clearCache( [ $src ] );
		$fresh = $backend->getFileStat( [ 'src' => $src, 'latest' => false ] );
		$this->assertIsArray( $fresh );
		$this->assertSame( 42, $fresh['size'] );
	}

	/**
	 * Verify that latest=true discovering a missing object invalidates MediaWiki's
	 * inherited 7-day WANObjectCache positive stat entry.
	 *
	 * @covers AmazonS3FileBackend::doGetFileStat
	 * @covers AmazonS3FileBackend::doDeleteInternal
	 * @covers AmazonS3FileBackend::invalidateCacheFor
	 */
	public function testWanCacheInvalidatedWhenLatestOrDeleteConfirmsMissing() {
		$src = 'mwstore://AmazonS3/local-public/d/de/WanDeleted.png';
		$args = [ 'Bucket' => 'test-bucket', 'Key' => 'd/de/WanDeleted.png' ];

		$wanBacking = new HashBagOStuff();
		$wanCache = new WANObjectCache( [ 'cache' => $wanBacking ] );
		$statCache = new HashBagOStuff();

		$mock = new MockHandler( [
			// 1. Initial positive stat populates both statCache and inherited WANObjectCache
			new Result( [
				'LastModified' => DateTimeResult::fromISO8601( '2026-01-02T03:04:05Z' ),
				'ContentLength' => 555,
				'ETag' => '"etag-wan"',
				'Metadata' => [ 'sha1base36' => 'sha1wan' ],
			] ),
			// 2. Out-of-band delete: latest=true gets 404
			$this->makeS3Exception( 'HeadObject', $args, 404, 'NotFound', 'NotFound' ),
		] );

		$backend = $this->makeBackend( $mock, $statCache, new HashBagOStuff(), $wanCache );
		$initial = $backend->getFileStat( [ 'src' => $src ] );
		$this->assertIsArray( $initial );
		$this->assertSame( 555, $initial['size'] );

		// Confirm positive stat is present in WAN cache after clearing process cache
		$backend->clearCache( [ $src ] );
		$fromWan = $backend->getFileStat( [ 'src' => $src, 'latest' => false ] );
		$this->assertIsArray( $fromWan );
		$this->assertSame( 1, $mock->count(), 'WAN cache should serve positive stat without S3 call' );

		// latest=true sees 404 and invalidates inherited WAN cache + sets 60s negative statCache
		$this->assertFalse( $backend->getFileStat( [ 'src' => $src, 'latest' => true ] ) );

		// Clear process cache and verify ordinary stat returns false (NOT stale positive WAN cache!)
		$backend->clearCache( [ $src ] );
		$this->assertFalse( $backend->getFileStat( [ 'src' => $src, 'latest' => false ] ) );
		$this->assertSame( 0, $mock->count() );

		// Also verify doDeleteInternal() with NoSuchKey + ignoreMissingSource invalidates caches
		$src2 = 'mwstore://AmazonS3/local-public/d/de/IgnoreMissing.png';
		$args2 = [ 'Bucket' => 'test-bucket', 'Key' => 'd/de/IgnoreMissing.png' ];
		$mock2 = new MockHandler( [
			new Result( [
				'LastModified' => DateTimeResult::fromISO8601( '2026-01-02T03:04:05Z' ),
				'ContentLength' => 777,
				'ETag' => '"etag-del"',
				'Metadata' => [ 'sha1base36' => 'sha1del' ],
			] ),
			$this->makeS3Exception( 'DeleteObject', $args2, 404, 'NoSuchKey', 'NoSuchKey' ),
			$this->makeS3Exception( 'HeadObject', $args2, 404, 'NotFound', 'NotFound' ),
		] );
		$statCache2 = new HashBagOStuff();
		$wanCache2 = new WANObjectCache( [ 'cache' => new HashBagOStuff() ] );
		$backend2 = $this->makeBackend( $mock2, $statCache2, new HashBagOStuff(), $wanCache2 );

		$this->assertIsArray( $backend2->getFileStat( [ 'src' => $src2 ] ) );
		$delStatus = $backend2->doDeleteInternal( [ 'src' => $src2, 'ignoreMissingSource' => true ] );
		$this->assertTrue( $delStatus->isGood() );
		$this->assertFalse( $statCache2->get( $backend2->getStatCacheKey( $src2 ) ) );

		$backend2->clearCache( [ $src2 ] );
		$this->assertFalse( $backend2->getFileStat( [ 'src' => $src2, 'latest' => false ] ) );
	}

	/**
	 * @covers AmazonS3FileBackend::probeContainerSecurity
	 * @covers AmazonS3FileBackend::isSecure
	 * @covers AmazonS3FileBackend::getObjectACL
	 */
	public function testContainerSecurityProbeFailsClosedOnAllErrorsWithoutCaching() {
		$args = [ 'Bucket' => 'test-bucket', 'Key' => '.htsecure' ];
		$mock = new MockHandler( [
			$this->makeS3Exception( 'HeadObject', $args, 503, 'ServiceUnavailable', 'HTTP 503' ),
			$this->makeS3Exception( 'HeadObject', $args, 403, null, 'HTTP 403 empty body' ),
			$this->makeS3Exception( 'HeadObject', $args, 403, 'AccessDenied', 'HTTP 403 AccessDenied' ),
			$this->makeS3Exception( 'HeadObject', $args, 400, 'BadRequest', 'HTTP 400' ),
			$this->makeS3Exception( 'HeadObject', $args, 429, 'TooManyRequests', 'HTTP 429' ),
			$this->makeS3Exception( 'HeadObject', $args, 404, 'NoSuchBucket', 'NoSuchBucket' ),
			$this->makeS3Exception( 'HeadObject', $args, 404, 'SymlinkTargetNotExist', 'OSS Symlink' ),
			$this->makeAwsException( 'HeadObject', $args, 500, 'InternalError', 'Base AwsException' ),
			$this->makeConnectException( 'Connection refused' ),
			// Confirmed missing .htsecure -> false / public-read, cached
			$this->makeS3Exception( 'HeadObject', $args, 404, 'NotFound', '404 NotFound' ),
			// Confirmed existing .htsecure on deleted container -> true / private, cached
			new Result( [] ),
		] );

		$secBacking = new HashBagOStuff();
		$backend = $this->makeBackend( $mock, new HashBagOStuff(), $secBacking );
		$pubKey = $backend->getCacheKey( 'testwiki-local-public' );
		$delKey = $backend->getCacheKey( 'testwiki-local-deleted' );

		for ( $i = 0; $i < 9; $i++ ) {
			$this->assertSame(
				'private',
				$backend->getObjectACL( 'testwiki-local-public' ),
				"Error case #$i must fail closed to private ACL"
			);
			$this->assertFalse(
				$secBacking->get( $pubKey ),
				"Error case #$i must not cache container security"
			);
		}
		// NoSuchBucket suppresses trigger_error under MW_PHPUNIT_TEST -> 8 warnings
		$this->assertCount( 8, $this->capturedWarnings );

		$this->assertSame( 'public-read', $backend->getObjectACL( 'testwiki-local-public' ) );
		$this->assertSame( 'public-read', $secBacking->get( $pubKey ) );

		$this->assertSame( 'private', $backend->getObjectACL( 'testwiki-local-deleted' ) );
		$this->assertSame( 'private', $secBacking->get( $delKey ) );
	}

	/**
	 * @covers AmazonS3FileBackend::doSecureInternal
	 * @covers AmazonS3FileBackend::doPublishInternal
	 * @covers AmazonS3FileBackend::probeContainerSecurity
	 */
	public function testDoSecureAndDoPublishHandleIndeterminateProbeSafely() {
		$args = [ 'Bucket' => 'test-bucket', 'Key' => '.htsecure' ];

		// 1. doSecureInternal() on HTTP 503 HEAD must NOT skip creating .htsecure
		$mockSecure = new MockHandler( [
			$this->makeS3Exception( 'HeadObject', $args, 503, 'ServiceUnavailable', 'HEAD 503' ),
			new Result( [] ), // PutObject(.htsecure) succeeds
		] );
		$secBacking1 = new HashBagOStuff();
		$backend1 = $this->makeBackend( $mockSecure, new HashBagOStuff(), $secBacking1 );
		$secureStatus = $backend1->doSecureInternal( 'testwiki-local-public', '', [ 'noAccess' => true ] );
		$this->assertTrue( $secureStatus->isGood() );
		$this->assertSame( 0, $mockSecure->count(), 'doSecureInternal must issue PutObject after 503 probe' );
		$this->assertSame( 'private', $secBacking1->get( $backend1->getCacheKey( 'testwiki-local-public' ) ) );

		// 2. doPublishInternal() on HTTP 503 HEAD must fail without calling DeleteObject or caching
		$mockPublishErr = new MockHandler( [
			$this->makeS3Exception( 'HeadObject', $args, 503, 'ServiceUnavailable', 'HEAD 503' ),
		] );
		$secBacking2 = new HashBagOStuff();
		$backend2 = $this->makeBackend( $mockPublishErr, new HashBagOStuff(), $secBacking2 );
		$pubErrStatus = $backend2->doPublishInternal( 'testwiki-local-public', '', [ 'access' => true ] );
		$this->assertFalse( $pubErrStatus->isOK(), 'doPublishInternal must return fatal on indeterminate probe' );
		$this->assertFalse( $secBacking2->get( $backend2->getCacheKey( 'testwiki-local-public' ) ) );

		// 3. doPublishInternal() on confirmed true (200) deletes .htsecure and caches public-read
		$mockPublishOk = new MockHandler( [
			new Result( [] ), // HeadObject 200 -> confirmed secure
			new Result( [] ), // DeleteObject(.htsecure) succeeds
		] );
		$secBacking3 = new HashBagOStuff();
		$backend3 = $this->makeBackend( $mockPublishOk, new HashBagOStuff(), $secBacking3 );
		$pubOkStatus = $backend3->doPublishInternal( 'testwiki-local-public', '', [ 'access' => true ] );
		$this->assertTrue( $pubOkStatus->isGood() );
		$this->assertSame( 0, $mockPublishOk->count() );
		$this->assertSame( 'public-read', $secBacking3->get( $backend3->getCacheKey( 'testwiki-local-public' ) ) );
	}

	/**
	 * Helper to create a backend whose S3Client runs raw PSR-7 HTTP responses through the
	 * real AWS SDK response/error parser (exercising XmlErrorParser::parseHeaders()).
	 *
	 * @param array $httpResponses
	 * @param HashBagOStuff $statCache
	 * @param HashBagOStuff $securityBacking
	 * @return TestingAccessWrapper
	 */
	private function makeHttpMockBackend(
		array $httpResponses,
		HashBagOStuff $statCache,
		HashBagOStuff $securityBacking
	): TestingAccessWrapper {
		$guzzleMock = new GuzzleMockHandler( $httpResponses );
		$httpHandler = new GuzzleHandler(
			new GuzzleClient( [ 'handler' => HandlerStack::create( $guzzleMock ) ] )
		);
		$client = new S3Client( [
			'version' => '2006-03-01',
			'region' => 'us-east-1',
			'credentials' => [ 'key' => 'test', 'secret' => 'test' ],
			'retries' => 0,
			'http_handler' => $httpHandler,
		] );

		$backend = new AmazonS3FileBackend( [
			'name' => 'AmazonS3',
			'wikiId' => 'testwiki',
			'domainId' => 'testwiki',
			'lockManager' => new NullLockManager( [] ),
			'containerPaths' => [
				'testwiki-local-public' => 'test-bucket',
				'testwiki-local-deleted' => 'test-bucket/deleted',
			],
			'awsRegion' => 'us-east-1',
			'awsKey' => 'test',
			'awsSecret' => 'test',
			'privateWiki' => false,
			'useACL' => true,
			'logger' => new NullLogger(),
		] );

		$wrapper = TestingAccessWrapper::newFromObject( $backend );
		$wrapper->client = $client;
		$wrapper->statCache = $statCache;
		$wrapper->containerSecurityCache = new CachedBagOStuff( $securityBacking );

		return $wrapper;
	}

	/**
	 * Verify bodyless Aliyun OSS HEAD 404 responses carrying base64 XML in x-oss-err
	 * through the real S3Client HTTP error parser.
	 *
	 * @covers AmazonS3FileBackend::isMissingObjectException
	 * @covers AmazonS3FileBackend::statUncached
	 * @covers AmazonS3FileBackend::probeContainerSecurity
	 * @covers AmazonS3FileBackend::getStatCacheKey
	 * @covers AmazonS3FileBackend::getCacheKey
	 */
	public function testAliyunOssHeaderErrorsAndVersionedCacheKeys() {
		$src = 'mwstore://AmazonS3/local-public/o/os/OssTest.png';
		$makeOss404 = static function ( string $headerVal ): Response {
			return new Response( 404, [ 'x-oss-err' => $headerVal ] );
		};

		$responses = [
			// 1. NoSuchBucket in x-oss-err (stat + security probe)
			$makeOss404( base64_encode( '<Error><Code>NoSuchBucket</Code></Error>' ) ),
			$makeOss404( base64_encode( '<Error><Code>NoSuchBucket</Code></Error>' ) ),
			// 2. SymlinkTargetNotExist in x-oss-err (stat + security probe)
			$makeOss404( base64_encode( '<Error><Code>SymlinkTargetNotExist</Code></Error>' ) ),
			$makeOss404( base64_encode( '<Error><Code>SymlinkTargetNotExist</Code></Error>' ) ),
			// 3. Malformed non-base64 x-oss-err (stat + security probe)
			$makeOss404( '!!!not-valid-base64!!!' ),
			$makeOss404( '!!!not-valid-base64!!!' ),
			// 4. Valid base64 XML without <Code> (stat + security probe)
			$makeOss404( base64_encode( '<Error><Message>Missing code</Message></Error>' ) ),
			$makeOss404( base64_encode( '<Error><Message>Missing code</Message></Error>' ) ),
			// 5. Confirmed NoSuchKey in x-oss-err (stat + security probe)
			$makeOss404( base64_encode( '<Error><Code>NoSuchKey</Code></Error>' ) ),
			$makeOss404( base64_encode( '<Error><Code>NoSuchKey</Code></Error>' ) ),
		];

		$statCache = new HashBagOStuff();
		$secBacking = new HashBagOStuff();
		$backend = $this->makeHttpMockBackend( $responses, $statCache, $secBacking );

		// Confirm versioned cache keys
		$statKey = $backend->getStatCacheKey( $src );
		$secKey = $backend->getCacheKey( 'testwiki-local-public' );
		$this->assertStringContainsString( 'StatCacheV2', $statKey );
		$this->assertStringContainsString( 'containerSecurityV2', $secKey );

		// Cases 1-4 must all fail safe (null for stat, null/private for security, nothing cached)
		for ( $i = 0; $i < 4; $i++ ) {
			$this->assertNull( $backend->getFileStat( [ 'src' => $src ] ) );
			$this->assertFalse( $statCache->get( $statKey ) );
			$this->assertSame( 'private', $backend->getObjectACL( 'testwiki-local-public' ) );
			$this->assertFalse( $secBacking->get( $secKey ) );
		}
		$this->assertCount( 8, $this->capturedWarnings );

		// Case 5 (NoSuchKey in x-oss-err) is confirmed missing
		$this->assertFalse( $backend->getFileStat( [ 'src' => $src ] ) );
		$this->assertSame( 0, $statCache->get( $statKey ) );
		$this->assertSame( 'public-read', $backend->getObjectACL( 'testwiki-local-public' ) );
		$this->assertSame( 'public-read', $secBacking->get( $secKey ) );
	}
}
