<?php
/**
 * Copyright (с) Cloud Linux GmbH & Cloud Linux Software, Inc 2010-2025 All Rights Reserved
 *
 * Licensed under CLOUD LINUX LICENSE AGREEMENT
 * https://www.cloudlinux.com/legal/
 */

namespace CloudLinux\Imunify\App\Defender;

use CloudLinux\Imunify\App\AccessManager;
use CloudLinux\Imunify\App\DataStore;
use CloudLinux\Imunify\App\Defender\Model\Rule;

/**
 * Collects the browser-side payloads carried by the loaded WAF rules.
 *
 * One payload per campaign, so a new campaign can sit in detect while an
 * established one stays in enforce, and either can be switched off on its own.
 *
 * @since 4.1.2
 */
class ServiceWorkerPayloads {

	/**
	 * Highest payload schema the bundled script understands.
	 */
	const SCHEMA_MAX = 1;

	/**
	 * Most payloads one page will ever act on.
	 *
	 * A bad ruleset must not be able to make a page do unbounded work.
	 */
	const MAX_PAYLOADS = 5;

	const CONTEXTS = 'admin,login,frontend';

	/**
	 * Provider the rules are read from, on first use.
	 *
	 * @var RuleProvider
	 */
	private $ruleProvider;

	/**
	 * Disabled rules manager, when the site has one.
	 *
	 * @var DisabledRulesManager|null
	 */
	private $disabledRulesManager;

	/**
	 * Data store the licence is read from, when the site has one.
	 *
	 * @var DataStore|null
	 */
	private $dataStore;

	/**
	 * Whether this installation may run a payload in enforcing mode.
	 *
	 * @var bool|null Memoised licence answer; null until first asked.
	 */
	private $enforcementAllowed = null;

	/**
	 * Collected payloads, keyed by payload id.
	 *
	 * @var array|null
	 */
	private $collected;

	/**
	 * Resolved target of each payload's rule, keyed by payload id.
	 *
	 * Kept beside the payloads rather than inside them: an entry is serialised
	 * into every page the script runs on, and the browser has no use for this.
	 *
	 * @var array
	 */
	private $targets = array();

	/**
	 * Constructor.
	 *
	 * The provider is held rather than its rules, so nothing is walked until a
	 * page actually asks. Most requests never reach a document head or the
	 * reporting endpoint, and those requests should pay nothing for this.
	 *
	 * @param RuleProvider              $ruleProvider         Provider the rules are read from.
	 * @param DisabledRulesManager|null $disabledRulesManager Disabled rules manager, when the site has one.
	 * @param DataStore|null            $dataStore            Data store the licence is read from.
	 */
	public function __construct( RuleProvider $ruleProvider, $disabledRulesManager = null, $dataStore = null ) {
		$this->ruleProvider         = $ruleProvider;
		$this->disabledRulesManager = $disabledRulesManager;
		$this->dataStore            = $dataStore;
	}

	/**
	 * Whether this installation may run a payload in enforcing mode.
	 *
	 * ImunifyAV and AV+ are monitoring-only products, so a payload must report
	 * without touching the visitor's browser there. The answer is read once and
	 * only when a payload rule is actually present, so a site running none
	 * never reads scan data at all.
	 *
	 * It fails closed: an unknown licence is not Imunify360, and unregistering
	 * a visitor's service workers on a guess is the outcome this prevents.
	 *
	 * @return bool
	 */
	private function mayEnforce() {
		if ( null === $this->enforcementAllowed ) {
			$this->enforcementAllowed = AccessManager::isKnownNonAvLicense( $this->dataStore );
		}

		return $this->enforcementAllowed;
	}

	/**
	 * Every enabled payload the site is running, keyed by payload id.
	 *
	 * The context and the sample rate are deliberately not applied here. A
	 * finding made on the front end is flushed from wp-admin on a later page
	 * load, so the reporter has to recognise a payload that the current page
	 * would not itself run.
	 *
	 * @return array
	 */
	public function all() {
		if ( null !== $this->collected ) {
			return $this->collected;
		}

		$collected = array();

		foreach ( $this->ruleProvider->loadRules()->getRules() as $rule ) {
			if ( count( $collected ) >= self::MAX_PAYLOADS ) {
				break;
			}

			$entry = $this->normalise( $rule );
			if ( null === $entry ) {
				continue;
			}

			// A later rule must not silently replace an earlier one's signature,
			// which is the whole failure the payload array exists to prevent.
			if ( isset( $collected[ $entry['id'] ] ) ) {
				continue;
			}

			$collected[ $entry['id'] ]     = $entry;
			$this->targets[ $entry['id'] ] = $this->ruleProvider->getTargetInfo( $rule );
		}

		$this->collected = $collected;

		return $collected;
	}

	/**
	 * Payloads that should run in a context, in the order they were loaded.
	 *
	 * @param string $context One of admin, login, frontend.
	 *
	 * @return array List of payload entries.
	 */
	public function forContext( $context ) {
		$running = array();

		foreach ( $this->all() as $entry ) {
			if ( ! in_array( $context, $entry['contexts'], true ) ) {
				continue;
			}

			if ( ! $this->sampled( $entry['sample_rate'] ) ) {
				continue;
			}

			$running[] = $entry;
		}

		return $running;
	}

	/**
	 * Look one payload up by the id the browser reported.
	 *
	 * The id is a lookup key and never anything else. Interpolating it into an
	 * incident would turn the reporting endpoint into the generic
	 * incident-reporting hole this design exists to avoid.
	 *
	 * @param string $id Payload id as the browser sent it.
	 *
	 * @return array|null
	 */
	public function find( $id ) {
		$all = $this->all();

		return isset( $all[ $id ] ) ? $all[ $id ] : null;
	}

	/**
	 * The target a payload's rule names, as it resolves on this site.
	 *
	 * A rule only survives loading when its target is present and its version
	 * constraint holds, so a collected payload always has one.
	 *
	 * @param string $id Payload id.
	 *
	 * @return \CloudLinux\Imunify\App\Defender\Model\TargetInfo|null
	 */
	public function targetInfoFor( $id ) {
		$this->all();

		return isset( $this->targets[ $id ] ) ? $this->targets[ $id ] : null;
	}

	/**
	 * Budgets that bound the whole page rather than one payload.
	 *
	 * @return array
	 */
	public function sharedLimits() {
		$all = $this->all();

		if ( empty( $all ) ) {
			return array(
				'max_fetches_per_session' => 3,
				'reload_max'              => 1,
				'max_events'              => 20,
			);
		}

		// Both blocks are always filled in, so a zero here was asked for: a rule
		// saying never fetch a body, or never reload. Treating it as "unset" and
		// substituting the default would do the opposite of what it asked.
		$maxFetches = 0;
		$maxReloads = 0;
		$maxEvents  = 0;

		foreach ( $all as $entry ) {
			$maxFetches = max( $maxFetches, (int) $entry['limits']['max_fetches_per_session'] );
			$maxReloads = max( $maxReloads, (int) $entry['actions']['reload']['max'] );
			$maxEvents  = max( $maxEvents, (int) $entry['report']['max_events'] );
		}

		return array(
			'max_fetches_per_session' => $maxFetches,
			'reload_max'              => $maxReloads,

			// The report queue and the recurrence list are one store each, shared by
			// every payload, so their cap has to be shared too. Taking one payload's
			// value would let it evict another payload's findings before they were
			// ever sent.
			'max_events'              => $maxEvents,
		);
	}

	/**
	 * Turn a rule's payload into the entry the script receives.
	 *
	 * @param Rule $rule Rule to read.
	 *
	 * @return array|null Null when the rule carries no payload this site runs.
	 */
	private function normalise( Rule $rule ) {
		if ( ! $rule->hasPayload() ) {
			return null;
		}

		if ( null !== $this->disabledRulesManager && $this->disabledRulesManager->isRuleDisabled( $rule->getId() ) ) {
			return null;
		}

		$payload = $rule->getPayload();

		if ( empty( $payload['enabled'] ) ) {
			return null;
		}

		$schema = isset( $payload['schema'] ) ? (int) $payload['schema'] : 0;
		if ( $schema < 1 || $schema > self::SCHEMA_MAX ) {
			return null;
		}

		$id = isset( $payload['id'] ) ? (string) $payload['id'] : '';
		if ( '' === $id || ! preg_match( '/^[A-Za-z0-9._-]{1,64}$/', $id ) ) {
			return null;
		}

		$contexts = $this->contexts( $payload );
		if ( empty( $contexts ) ) {
			return null;
		}

		// An AV-family or unknown licence downgrades the payload to reporting
		// before either reader below sees it, so the browser script and the
		// incident record agree on one answer.
		$enforce = ! empty( $payload['enforce'] ) && $this->mayEnforce();

		return array(
			'id'          => $id,
			'version'     => isset( $payload['version'] ) ? (int) $payload['version'] : 0,
			'schema'      => $schema,
			'rule_id'     => $rule->getId(),
			'cve'         => $rule->getCve(),
			'mode'        => $enforce ? 'enforce' : 'detect',
			'run_at'      => isset( $payload['run_at'] ) && 'load' === $payload['run_at'] ? 'load' : 'immediate',
			'contexts'    => $contexts,
			'sample_rate' => $this->sampleRate( $payload ),
			'match'       => isset( $payload['match'] ) && is_array( $payload['match'] ) ? $payload['match'] : array(),
			'actions'     => $this->actions( $payload, $enforce ),
			'limits'      => $this->limits( $payload ),
			'report'      => $this->reportSettings( $payload ),
		);
	}

	/**
	 * Contexts a payload declares, keeping only the ones the script runs in.
	 *
	 * @param array $payload Raw payload.
	 *
	 * @return array
	 */
	private function contexts( $payload ) {
		$known    = explode( ',', self::CONTEXTS );
		$declared = isset( $payload['contexts'] ) ? (array) $payload['contexts'] : array();
		$contexts = array();

		foreach ( $declared as $context ) {
			if ( is_string( $context ) && in_array( $context, $known, true ) && ! in_array( $context, $contexts, true ) ) {
				$contexts[] = $context;
			}
		}

		return $contexts;
	}

	/**
	 * Sample rate a payload declares, clamped to the range the field means.
	 *
	 * @param array $payload Raw payload.
	 *
	 * @return float
	 */
	private function sampleRate( $payload ) {
		if ( ! isset( $payload['sample_rate'] ) || ! is_numeric( $payload['sample_rate'] ) ) {
			return 1.0;
		}

		return max( 0.0, min( 1.0, (float) $payload['sample_rate'] ) );
	}

	/**
	 * Whether this page view falls inside a payload's sample.
	 *
	 * @param float $rate Sample rate between 0 and 1.
	 *
	 * @return bool
	 */
	private function sampled( $rate ) {
		if ( $rate >= 1.0 ) {
			return true;
		}

		if ( $rate <= 0.0 ) {
			return false;
		}

		return wp_rand( 1, 1000000 ) <= (int) round( $rate * 1000000 );
	}

	/**
	 * Action block with the defaults the script relies on filled in.
	 *
	 * @param array $payload   Raw payload.
	 * @param bool  $enforcing Whether the payload acts rather than only reporting.
	 *
	 * @return array
	 */
	private function actions( $payload, $enforcing ) {
		$actions = isset( $payload['actions'] ) && is_array( $payload['actions'] ) ? $payload['actions'] : array();
		$reload  = isset( $actions['reload'] ) && is_array( $actions['reload'] ) ? $actions['reload'] : array();

		// An enforcing payload reloads by default. Only a reload evicts a worker
		// that is already controlling the open page, so requiring a rule to ask
		// for it separately would make the common case the one that half works.
		$actions['reload'] = array_merge(
			array(
				'enabled'      => $enforcing,
				'max'          => 1,
				'message_key'  => 'worker_removed_reloading',
				'message_text' => '',
			),
			$reload
		);

		// Silent unless the rule asks, and per context rather than wholesale: a
		// dialog is the only thing a visitor ever sees from this feature, so it
		// is opt-in, and naming one context must not silently re-enable the
		// default in the others.
		$declaredPrompt              = isset( $reload['prompt'] ) && is_array( $reload['prompt'] ) ? $reload['prompt'] : array();
		$actions['reload']['prompt'] = array();

		foreach ( explode( ',', self::CONTEXTS ) as $context ) {
			$style                                   = isset( $declaredPrompt[ $context ] ) ? $declaredPrompt[ $context ] : 'none';
			$actions['reload']['prompt'][ $context ] = in_array( $style, array( 'none', 'alert', 'confirm' ), true )
				? $style
				: 'none';
		}

		$actions['reload']['max'] = max( 0, (int) $actions['reload']['max'] );

		return $actions;
	}

	/**
	 * Bounds for each limit, as default, lowest and highest.
	 *
	 * The rule schema checks these too, but a page must not do unbounded work
	 * because a ruleset reached it saying so — and a value that is not a number
	 * at all would reach the browser as NaN, where a fetch timeout of NaN fires
	 * at once and silently stops body matching while still spending the budget.
	 *
	 * @return array
	 */
	private static function limitBounds() {
		return array(
			'max_body_bytes'          => array( 262144, 1024, 1048576 ),
			'max_fetches_per_session' => array( 3, 0, 10 ),
			'fetch_timeout_ms'        => array( 3000, 250, 10000 ),
			// The script reads a missing or zero value as its default of seven, so
			// zero cannot mean "do not cache" and the floor is one day.
			'verdict_ttl_days'        => array( 7, 1, 90 ),
		);
	}

	/**
	 * Limit block, with every value a number inside its range.
	 *
	 * @param array $payload Raw payload.
	 *
	 * @return array
	 */
	private function limits( $payload ) {
		$declared = isset( $payload['limits'] ) && is_array( $payload['limits'] ) ? $payload['limits'] : array();
		$limits   = array();

		foreach ( self::limitBounds() as $name => $bounds ) {
			list( $default, $lowest, $highest ) = $bounds;

			$limits[ $name ] = isset( $declared[ $name ] ) && is_numeric( $declared[ $name ] )
				? max( $lowest, min( $highest, (int) $declared[ $name ] ) )
				: $default;
		}

		return $limits;
	}

	/**
	 * Report block, with the queue size a number inside its range.
	 *
	 * @param array $payload Raw payload.
	 *
	 * @return array
	 */
	private function reportSettings( $payload ) {
		$declared = isset( $payload['report'] ) && is_array( $payload['report'] ) ? $payload['report'] : array();

		// Capped at what one request to the endpoint can carry. A larger queue
		// would be sent in full and only partly recorded, because the endpoint
		// answers success for the part it accepted.
		$maxEvents = isset( $declared['max_events'] ) && is_numeric( $declared['max_events'] )
			? max( 1, min( ServiceWorkerReporter::MAX_EVENTS_PER_REQUEST, (int) $declared['max_events'] ) )
			: 20;

		$ttl = isset( $declared['event_ttl_days'] ) && is_numeric( $declared['event_ttl_days'] )
			? max( 1, min( 90, (int) $declared['event_ttl_days'] ) )
			: 14;

		return array(
			'once_per'       => 'fingerprint',
			'max_events'     => $maxEvents,
			'event_ttl_days' => $ttl,
		);
	}
}
