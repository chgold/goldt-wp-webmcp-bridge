<?php
/**
 * Rate limiter class file.
 *
 * @package GoldtWebMCP
 */

namespace GoldtWebMCP\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles API rate limiting using Redis or WordPress transients.
 *
 * Counters are kept per identifier (per user) in a minute window and an hour window. Redis is
 * optional: when a server answers it holds the counters; otherwise WordPress transients do
 * (the options table, or the site's persistent object cache when it has one) — the same keys,
 * the same limits, the same answers.
 *
 * Looking for Redis is quiet and cheap (1.8.0):
 *   - nothing is tried until a rate check is actually needed (a page view that calls no tool
 *     opens no connection);
 *   - the answer is found once per request and shared by every instance;
 *   - "no server" is remembered across requests for RETRY_AFTER seconds in one autoloaded
 *     option (no extra query), so a missing server does not cost a connection attempt on
 *     every request;
 *   - a failure is written to the PHP error log at most once per LOG_INTERVAL, and only when
 *     the site owner explicitly configured a Redis host (REDIS_HOST) and WP_DEBUG is on. A
 *     site that never configured Redis logs nothing.
 *
 * Fail safe (1.8.0): anything the Redis client throws — an \Exception (no server, a dropped
 * connection) or an \Error (a class or interface of the bundled library that cannot be loaded) —
 * is treated like "no server": the transient counters answer, the request goes on.
 *
 * @package GoldtWebMCP
 */
class Rate_Limiter {

	/** Autoloaded option: array( 'down_until' => time, 'logged_at' => time ). */
	const STATE_OPTION = 'goldtwmcp_redis_state';

	/** Seconds "no Redis server" is remembered before one new attempt. */
	const RETRY_AFTER = 300;

	/** At most one log line about an unreachable, configured Redis host per this many seconds. */
	const LOG_INTERVAL = 86400;

	/**
	 * The Redis client of this request, shared by every instance: null = not looked for yet,
	 * false = not available, \Predis\Client = connected.
	 *
	 * @var \Predis\Client|false|null
	 */
	private static $client = null;

	/**
	 * Requests allowed per minute.
	 *
	 * @var int
	 */
	private $requests_per_minute = 50;

	/**
	 * Requests allowed per hour.
	 *
	 * @var int
	 */
	private $requests_per_hour = 1000;

	/**
	 * Constructor. Does not connect to anything: Redis is looked for on the first rate check.
	 */
	public function __construct() {
		$this->requests_per_minute = apply_filters( 'goldtwmcp_rate_limit_per_minute', 50 );
		$this->requests_per_hour   = apply_filters( 'goldtwmcp_rate_limit_per_hour', 1000 );
	}

	/**
	 * Did the site owner explicitly configure a Redis host (the REDIS_HOST environment
	 * variable)? Without it the limiter only tries the default local server, silently.
	 *
	 * @since 1.8.0
	 * @return bool
	 */
	public static function redis_configured() {
		return '' !== trim( (string) getenv( 'REDIS_HOST' ) );
	}

	/**
	 * Forget what this request found out about Redis (a new request starts like this).
	 * For tests; the stored "no server" memory is not touched.
	 *
	 * @since 1.8.0
	 * @return void
	 */
	public static function forget_redis() {
		self::$client = null;
	}

	/**
	 * The Redis client, or null when there is no usable server — found once per request.
	 *
	 * @return \Predis\Client|null
	 */
	private function redis() {
		if ( null === self::$client ) {
			self::$client = self::connect();
		}
		return false === self::$client ? null : self::$client;
	}

	/**
	 * One attempt to reach Redis, unless a recent attempt already failed.
	 *
	 * @return \Predis\Client|false
	 */
	private static function connect() {
		if ( ! class_exists( 'Predis\Client' ) ) {
			return false;
		}
		$state = \get_option( self::STATE_OPTION, array() );
		if ( is_array( $state ) && (int) ( $state['down_until'] ?? 0 ) > time() ) {
			return false;
		}

		try {
			$redis_host = getenv( 'REDIS_HOST' );
			$redis_port = getenv( 'REDIS_PORT' );

			$redis_config = array(
				'scheme' => 'tcp',
				'host'   => $redis_host ? $redis_host : '127.0.0.1',
				'port'   => $redis_port ? $redis_port : 6379,
			);

			$password = getenv( 'REDIS_PASSWORD' );
			if ( $password ) {
				$redis_config['password'] = $password;
			}

			$client = new \Predis\Client( $redis_config );
			$client->ping();
			return $client;
		} catch ( \Throwable $e ) {
			self::redis_down( 'Redis connection failed - ' . $e->getMessage(), 'redis_init' );
			return false;
		}
	}

	/**
	 * Redis did not answer: use transients for the rest of this request, remember it for
	 * RETRY_AFTER seconds, and tell the site owner at most once per LOG_INTERVAL — only when a
	 * Redis host was explicitly configured.
	 *
	 * @param string $message Error message.
	 * @param string $context Context identifier.
	 * @return void
	 */
	private static function redis_down( $message, $context ) {
		self::$client = false;
		$now          = time();
		$state        = \get_option( self::STATE_OPTION, array() );
		$logged_at    = is_array( $state ) ? (int) ( $state['logged_at'] ?? 0 ) : 0;

		if ( self::redis_configured() && $now - $logged_at >= self::LOG_INTERVAL ) {
			$logged_at = $now;
			/**
			 * Filter: write the (at most daily) line about an unreachable configured Redis
			 * host to the PHP error log? Default: only in debug mode.
			 *
			 * @since 1.8.0
			 * @param bool $log Default WP_DEBUG.
			 */
			if ( \apply_filters( 'goldtwmcp_redis_log_failure', defined( 'WP_DEBUG' ) && WP_DEBUG ) ) {
				error_log( 'Goldnat AI Connect: ' . $message . ' Rate limits are kept in WordPress transients meanwhile; next attempt in ' . (int) ( self::RETRY_AFTER / 60 ) . ' minutes, next log line in 24 hours at the earliest.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		}
		// For monitoring: fired once per failed attempt (not per request), never logged by us.
		\do_action( 'goldtwmcp_rate_limiter_error', $message, $context );

		\update_option(
			self::STATE_OPTION,
			array(
				'down_until' => $now + self::RETRY_AFTER,
				'logged_at'  => $logged_at,
			),
			true
		);
	}

	/**
	 * Check if identifier is rate limited.
	 *
	 * @param string $identifier Unique identifier for the requester.
	 * @param string $action Action type for the key.
	 * @return array Rate limit result array.
	 */
	public function is_rate_limited( $identifier, $action = 'api_request' ) {
		$key_minute = $this->get_key( $identifier, $action, 'minute' );
		$key_hour   = $this->get_key( $identifier, $action, 'hour' );

		if ( $this->redis() ) {
			return $this->check_rate_redis( $key_minute, $key_hour );
		}
		return $this->check_rate_transients( $key_minute, $key_hour );
	}

	/**
	 * Record a request for rate limiting purposes.
	 *
	 * @param string $identifier Unique identifier for the requester.
	 * @param string $action Action type for the key.
	 * @return void
	 */
	public function record_request( $identifier, $action = 'api_request' ) {
		$key_minute = $this->get_key( $identifier, $action, 'minute' );
		$key_hour   = $this->get_key( $identifier, $action, 'hour' );

		if ( $this->redis() ) {
			$this->increment_redis( $key_minute, 60 );
			$this->increment_redis( $key_hour, 3600 );
		} else {
			$this->increment_transient( $key_minute, 60 );
			$this->increment_transient( $key_hour, 3600 );
		}
	}

	/**
	 * Check rate limit using Redis.
	 *
	 * @param string $key_minute Minute-window key.
	 * @param string $key_hour Hour-window key.
	 * @return array Rate limit result array.
	 */
	private function check_rate_redis( $key_minute, $key_hour ) {
		try {
			$count_minute = (int) $this->redis()->get( $key_minute );
			$count_hour   = (int) $this->redis()->get( $key_hour );

			if ( $count_minute >= $this->requests_per_minute ) {
				return array(
					'limited'     => true,
					'reason'      => 'rate_limit_per_minute',
					'limit'       => $this->requests_per_minute,
					'current'     => $count_minute,
					'retry_after' => 60,
				);
			}

			if ( $count_hour >= $this->requests_per_hour ) {
				return array(
					'limited'     => true,
					'reason'      => 'rate_limit_per_hour',
					'limit'       => $this->requests_per_hour,
					'current'     => $count_hour,
					'retry_after' => 3600,
				);
			}

			return array( 'limited' => false );
		} catch ( \Throwable $e ) {
			self::redis_down( 'Redis rate check failed - ' . $e->getMessage(), 'rate_check' );
			return $this->check_rate_transients( $key_minute, $key_hour );
		}
	}

	/**
	 * Check rate limit using WordPress transients.
	 *
	 * @param string $key_minute Minute-window key.
	 * @param string $key_hour Hour-window key.
	 * @return array Rate limit result array.
	 */
	private function check_rate_transients( $key_minute, $key_hour ) {
		$count_minute = (int) \get_transient( $key_minute );
		$count_hour   = (int) \get_transient( $key_hour );

		if ( $count_minute >= $this->requests_per_minute ) {
			return array(
				'limited'     => true,
				'reason'      => 'rate_limit_per_minute',
				'limit'       => $this->requests_per_minute,
				'current'     => $count_minute,
				'retry_after' => 60,
			);
		}

		if ( $count_hour >= $this->requests_per_hour ) {
			return array(
				'limited'     => true,
				'reason'      => 'rate_limit_per_hour',
				'limit'       => $this->requests_per_hour,
				'current'     => $count_hour,
				'retry_after' => 3600,
			);
		}

		return array( 'limited' => false );
	}

	/**
	 * Increment counter in Redis with expiry.
	 *
	 * @param string $key Redis key.
	 * @param int    $expiry Expiry time in seconds.
	 * @return void
	 */
	private function increment_redis( $key, $expiry ) {
		$redis = $this->redis();
		if ( ! $redis ) {
			// Redis went away earlier in this request.
			$this->increment_transient( $key, $expiry );
			return;
		}
		try {
			$current = $redis->incr( $key );

			if ( 1 === $current ) {
				$redis->expire( $key, $expiry );
			}
		} catch ( \Throwable $e ) {
			self::redis_down( 'Redis increment failed - ' . $e->getMessage(), 'increment' );
			$this->increment_transient( $key, $expiry );
		}
	}

	/**
	 * Increment counter in WordPress transient with expiry.
	 *
	 * @param string $key Transient key.
	 * @param int    $expiry Expiry time in seconds.
	 * @return void
	 */
	private function increment_transient( $key, $expiry ) {
		$current = (int) \get_transient( $key );
		++$current;
		\set_transient( $key, $current, $expiry );
	}

	/**
	 * Generate rate limit key for a given window.
	 *
	 * @param string $identifier Unique identifier for the requester.
	 * @param string $action Action type.
	 * @param string $window Time window ('minute' or 'hour').
	 * @return string Cache key.
	 */
	private function get_key( $identifier, $action, $window ) {
		$timestamp = 'minute' === $window
			? floor( time() / 60 )
			: floor( time() / 3600 );

		return sprintf(
			'goldtwmcp_rate_%s_%s_%s_%d',
			$action,
			$identifier,
			$window,
			$timestamp
		);
	}

	/**
	 * Get remaining requests for an identifier.
	 *
	 * @param string $identifier Unique identifier for the requester.
	 * @param string $action Action type for the key.
	 * @return array Remaining requests data.
	 */
	public function get_remaining_requests( $identifier, $action = 'api_request' ) {
		$key_minute = $this->get_key( $identifier, $action, 'minute' );
		$key_hour   = $this->get_key( $identifier, $action, 'hour' );

		$counts = null;
		if ( $this->redis() ) {
			try {
				$counts = array( (int) $this->redis()->get( $key_minute ), (int) $this->redis()->get( $key_hour ) );
			} catch ( \Throwable $e ) {
				self::redis_down( 'Redis read failed - ' . $e->getMessage(), 'remaining' );
			}
		}
		if ( null === $counts ) {
			$counts = array( (int) \get_transient( $key_minute ), (int) \get_transient( $key_hour ) );
		}
		list( $count_minute, $count_hour ) = $counts;

		return array(
			'remaining_per_minute' => max( 0, $this->requests_per_minute - $count_minute ),
			'remaining_per_hour'   => max( 0, $this->requests_per_hour - $count_hour ),
			'limit_per_minute'     => $this->requests_per_minute,
			'limit_per_hour'       => $this->requests_per_hour,
			'using_redis'          => null !== $this->redis(),
		);
	}

	/**
	 * Check whether Redis is being used.
	 *
	 * @return bool
	 */
	public function is_using_redis() {
		return null !== $this->redis();
	}

	/**
	 * Reset rate limits for an identifier.
	 *
	 * @param string $identifier Unique identifier for the requester.
	 * @param string $action Action type for the key.
	 * @return void
	 */
	public function reset_limits( $identifier, $action = 'api_request' ) {
		$key_minute = $this->get_key( $identifier, $action, 'minute' );
		$key_hour   = $this->get_key( $identifier, $action, 'hour' );

		if ( $this->redis() ) {
			try {
				$this->redis()->del( $key_minute );
				$this->redis()->del( $key_hour );
				return;
			} catch ( \Throwable $e ) {
				self::redis_down( 'Redis delete failed - ' . $e->getMessage(), 'reset' );
			}
		}
		\delete_transient( $key_minute );
		\delete_transient( $key_hour );
	}
}
