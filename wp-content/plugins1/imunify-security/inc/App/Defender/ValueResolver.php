<?php
/**
 * Copyright (с) Cloud Linux GmbH & Cloud Linux Software, Inc 2010-2025 All Rights Reserved
 *
 * Licensed under CLOUD LINUX LICENSE AGREEMENT
 * https://www.cloudlinux.com/legal/
 */

namespace CloudLinux\Imunify\App\Defender;

use CloudLinux\Imunify\App\Defender\Model\Condition;
use CloudLinux\Imunify\App\Defender\Model\ConditionSource;

/**
 * Resolves candidate values from a Request based on a parsed condition name.
 *
 * Handles the three resolution modes (field regex, scan-all, single field),
 * bracket-path navigation, URI decoding, and source dispatching.
 *
 * @since 3.0.0
 */
class ValueResolver {

	/**
	 * FILES sub-selectors that resolve to a value.
	 *
	 * Mirrors the cases handled by getFilesSubValue(); any other sub-selector
	 * resolves to null for every request.
	 *
	 * @since 4.1.0
	 *
	 * @var string[]
	 */
	const FILES_SUB_SELECTORS = array( 'name', 'filename', 'type', 'content', 'full_path' );

	/**
	 * Lower bound for the FILES leaf-extraction depth.
	 *
	 * In practice this IS the operative value: the derived term only overtakes
	 * it once ``max_input_nesting_level`` exceeds 126, so on a default host
	 * (64) and on any hardened one the depth in effect is 128. The derivation
	 * exists for the hosts above that, and the floor for the host where
	 * ini_get() is unreadable and casts to 0 — where a derived depth alone
	 * would flatten nothing at all. 128 is double the 63 levels PHP accepts at
	 * the default ini.
	 *
	 * @since 4.1.1
	 *
	 * @var int
	 */
	const FILES_LEAF_DEPTH_FLOOR = 128;

	/**
	 * Upper bound for the FILES leaf-extraction depth.
	 *
	 * Leaf extraction recurses, so the depth must stay finite even if a host sets
	 * an absurd ``max_input_nesting_level``. PHP cannot deliver a $_FILES tree
	 * anywhere near this deep; the ceiling exists so that a userland-mutated
	 * $_FILES (a plugin may rewrite it before the WAF runs) cannot turn a
	 * pathological single chain into unbounded recursion.
	 *
	 * @since 4.1.1
	 *
	 * @var int
	 */
	const FILES_LEAF_DEPTH_CEILING = 1024;

	/**
	 * Lower bound for the number of FILES leaves to collect.
	 *
	 * Derived alongside the depth for the same reason, and stated separately
	 * because the two fail differently: an exceeded depth stops a branch, an
	 * exceeded count stops collection outright and drops leaves silently. PHP
	 * caps a request at ``max_file_uploads`` parts (20 by default), so this is
	 * an order of magnitude above anything a real request can produce.
	 *
	 * @since 4.1.1
	 *
	 * @var int
	 */
	const FILES_LEAF_COUNT_FLOOR = 256;

	/**
	 * Resolve candidate values for a condition from the request.
	 *
	 * Returns a mixed[] of values (strings or arrays) that should each be
	 * tested by the caller's matcher. The caller is responsible for type
	 * checking and leaf extraction on array values.
	 *
	 * @param Condition $condition The condition to resolve values for.
	 * @param Request   $request   Request object.
	 *
	 * @return array Candidate values to test.
	 */
	public function resolveValues( Condition $condition, Request $request ) {
		if ( ! $condition->hasRequiredFields() ) {
			return array();
		}

		$parsed = $condition->parseName();
		$source = $parsed['source'];
		$values = array();

		if ( null !== $parsed['field_regex'] ) {
			$regexValues = $this->getFieldValuesByRegex( $request, $source, $parsed['field_regex'] );

			if ( null !== $parsed['bracket_path'] ) {
				$values = $this->navigateBracketPathIntoValues( array_values( $regexValues ), $parsed['bracket_path'] );
			} else {
				$values = array_values( $regexValues );
			}
		} elseif ( null === $parsed['field'] && $this->isCollectionSource( $source ) ) {
			$values = array_values( $this->getAllSourceValues( $request, $source ) );
		} elseif ( ConditionSource::FILES === $source && self::isFilesScanAll( $parsed ) ) {
			$filesParsed = self::parseFilesField( $parsed['field'] );
			$values      = self::getAllFilesSubValues( $request, $filesParsed['sub'] );
		} elseif ( ConditionSource::REQUEST_URI === $source ) {
			$values = array( $this->getDecodedUri( $request ) );
		} elseif ( null !== $parsed['bracket_path'] && self::bracketPathHasRegex( $parsed['bracket_path'] ) ) {
			$values = $this->resolveFieldWithRegexBrackets( $request, $parsed );
		} else {
			$value = $this->getFieldValue( $request, $parsed );

			if ( null !== $value ) {
				// FILES is already reduced to leaf strings by getFieldValue(), so
				// a multi or nested input contributes one candidate per part —
				// the same flat shape scan-all produces. Keeping FILES flat here
				// means no FILES value ever relies on the matcher's own leaf walk,
				// whose depth is tuned for ARGS.
				$values = ConditionSource::FILES === $source && is_array( $value )
					? $value
					: array( $value );
			}
		}

		// ARGS_NAMES is a field-less source — always returns all key names regardless of parsed field.
		if ( ConditionSource::ARGS_NAMES === $source ) {
			return $request->getArgNames();
		}

		if ( ConditionSource::ARGS === $source && ! empty( $values ) ) {
			return self::decodeArgValues( $values );
		}

		return $values;
	}

	/**
	 * Get field value from request based on parsed condition name.
	 *
	 * Supports bracket-notation for nested PHP arrays (e.g., ARGS:param[key]).
	 * Resolution order: nested array traversal first, literal key fallback.
	 *
	 * @param Request $request Request object.
	 * @param array   $parsed  Parsed condition name from Condition::parseNameString().
	 *
	 * @return string|array<string, mixed>|null Field value or null if not found.
	 */
	public function getFieldValue( $request, $parsed ) {
		$source      = $parsed['source'];
		$field       = $parsed['field'];
		$bracketPath = isset( $parsed['bracket_path'] ) ? $parsed['bracket_path'] : null;
		$rawField    = isset( $parsed['raw_field'] ) ? $parsed['raw_field'] : null;

		switch ( $source ) {
			case ConditionSource::ARGS:
				if ( null === $field ) {
					return null;
				}
				if ( null !== $bracketPath ) {
					$value = $request->resolveNestedGet( $field, $bracketPath );
					if ( null === $value ) {
						$value = $request->resolveNestedPost( $field, $bracketPath );
					}
					if ( null !== $value ) {
						return $value;
					}
					$value = $request->get( $rawField );
					if ( null === $value ) {
						$value = $request->post( $rawField );
					}
					return $value;
				}
				$fieldValue = $request->get( $field );
				if ( null === $fieldValue ) {
					$fieldValue = $request->post( $field );
				}
				return $fieldValue;
			case ConditionSource::REQUEST_URI:
				return $this->getDecodedUri( $request );
			case ConditionSource::FILES:
				if ( null === $field ) {
					return null;
				}
				if ( self::hasIndexedBracketPath( $parsed ) ) {
					// A FILES condition cannot navigate into a sub-value, so an
					// indexed path is a request the engine cannot honour. Resolve
					// to nothing rather than silently testing the whole value —
					// see flattenFilesValue()'s note on failing closed.
					return null;
				}
				$filesParsed = self::parseFilesField( $field );
				if ( null !== $filesParsed['sub'] ) {
					return self::flattenFilesValue(
						self::getFilesSubValue( $request, $filesParsed['field'], $filesParsed['sub'] )
					);
				}
				// The bare-entry form resolves to the entry's leaf values, not the
				// raw $_FILES entry: a rule matching FILES:<field> is asking about
				// the strings a client supplied, and the associative entry is not
				// something a matcher can test. Drops the non-string sub-keys
				// (error, size) as a side effect — see the CHANGELOG entry.
				return self::flattenFilesValue(
					self::withoutServerSubKeys( $request->getFile( $filesParsed['field'] ) )
				);
			case ConditionSource::REQUEST_COOKIES:
				if ( null === $field ) {
					return null;
				}
				return $request->cookie( $field );
			case ConditionSource::REQUEST_HEADERS:
				if ( null === $field ) {
					return null;
				}
				return $request->getHeader( $field );
			default:
				return null;
		}
	}

	/**
	 * Check whether a FILES field selects every uploaded file.
	 *
	 * Scan-all is written with an empty field before the sub-selector —
	 * ``FILES::name`` — mirroring ``ARGS``'s field-less scan-all. FILES cannot
	 * reuse the bare-source form (``FILES``) because a file has no single
	 * "value": the sub-selector is what says which part of each upload to test.
	 *
	 * Only the sub-selectors getFilesSubValue() understands qualify, so a
	 * typo such as ``FILES::nmae`` resolves to nothing instead of silently
	 * scanning every file with the wrong selector. An indexed bracket path
	 * disqualifies it for the same reason: FILES cannot navigate into a
	 * sub-value, so ``FILES::name[0]`` must not quietly scan every upload.
	 *
	 * @since 4.1.1
	 *
	 * @param array $parsed Parsed condition name from Condition::parseNameString().
	 *
	 * @return bool True if the field selects all uploaded files.
	 */
	public static function isFilesScanAll( array $parsed ) {
		$field = $parsed['field'];

		if ( ! is_string( $field ) || '' === $field ) {
			return false;
		}

		if ( self::hasIndexedBracketPath( $parsed ) ) {
			return false;
		}

		$filesParsed = self::parseFilesField( $field );

		return '' === $filesParsed['field']
			&& null !== $filesParsed['sub']
			&& in_array( $filesParsed['sub'], self::FILES_SUB_SELECTORS, true );
	}

	/**
	 * Check whether a bracket path asks to navigate into a value.
	 *
	 * An empty pair is not navigation: ``FILES:wc-upload-file[]`` is how a rule
	 * author writes the HTML name of a multi-file input, and PHP drops the
	 * brackets when it builds the $_FILES key, so the base field is what the
	 * request actually carries. A path with any non-empty segment
	 * (``FILES::name[0]``) IS navigation, and FILES has no resolver for it.
	 *
	 * @since 4.1.1
	 *
	 * @param array $parsed Parsed condition name from Condition::parseNameString().
	 *
	 * @return bool True if at least one segment names an index or key.
	 */
	public static function hasIndexedBracketPath( array $parsed ) {
		$bracketPath = isset( $parsed['bracket_path'] ) ? $parsed['bracket_path'] : null;

		if ( is_array( $bracketPath ) ) {
			foreach ( $bracketPath as $segment ) {
				if ( '' !== $segment ) {
					return true;
				}
			}
		}

		// The parser only lifts a TRAILING group into bracket_path, and skips
		// extraction entirely past MAX_FIELD_LENGTH_FOR_BRACKET. Either way a
		// non-empty group can still be sitting in the field text — mid-string in
		// FILES:doc[0]:name, or unextracted in a very long name — where it would
		// slip past the check above and flip not_exists from "false" to "true
		// for every request". Read the text rather than trust the split.
		$field = isset( $parsed['raw_field'] ) && is_string( $parsed['raw_field'] )
			? $parsed['raw_field']
			: $parsed['field'];

		if ( ! is_string( $field ) ) {
			return false;
		}

		// Non-empty group only: an empty pair is the HTML name of a multi-file
		// input, which normalizeFilesFieldKey() resolves to the base field.
		return (bool) preg_match( '/\[[^\[\]]+\]/', $field );
	}

	/**
	 * Depth limit for flattening a $_FILES sub-value.
	 *
	 * Derived rather than hard-coded. PHP mirrors an input's bracket shape into
	 * every $_FILES sub-key, so a file part named ``zz[a][b][c][d][e][f]`` puts
	 * the filename six levels down; anything shallower than PHP's own ceiling
	 * is therefore a rename away from being a bypass, and a fixed number has
	 * already produced two different off-by-one boundaries in this area.
	 *
	 * Measured on live multipart: $_FILES is exactly one level stricter than
	 * $_POST because the name/type/... sub-key costs a level, so PHP accepts
	 * ``max_input_nesting_level - 1`` bracket groups (63 at the default 64,
	 * 9 when the ini is lowered to 10) and drops deeper variables silently.
	 * The ``+ 2`` is calibrated, not slop. The sub-selector paths need to reach
	 * PHP's own ceiling of ini - 1; the bare-entry path walks one level further,
	 * because it starts at the entry and must step past the name/type/... key
	 * before it reaches the same leaves. So the worst internal consumer needs
	 * ini, and ``+ 2`` clears it with one level to spare.
	 *
	 * Deriving from the ini means no realistic host setting can open a gap, and
	 * the floor and ceiling keep the recursion finite. The ceiling is a genuine
	 * trade-off rather than a free win: a host setting max_input_nesting_level
	 * above the ceiling would once again be able to nest past the walk. Nothing
	 * plausible sets it there — it is 16x the default — and bounded recursion is
	 * worth more than covering that case, but it is a limit, not an absolute.
	 *
	 * @since 4.1.1
	 *
	 * @return int Maximum depth to walk.
	 */
	private static function filesLeafMaxDepth() {
		$iniDepth = (int) ini_get( 'max_input_nesting_level' );

		return min(
			self::FILES_LEAF_DEPTH_CEILING,
			max( self::FILES_LEAF_DEPTH_FLOOR, $iniDepth + 2 )
		);
	}

	/**
	 * Reduce a $_FILES value of any shape to what a matcher can test.
	 *
	 * A file input can be single (``zz``), multi (``zz[]``) or nested
	 * (``zz[x][y]``), and PHP mirrors that shape into every sub-key. Matchers
	 * take only a value — they cannot know which source it came from, so they
	 * cannot pick a per-source depth — which is why FILES is flattened here and
	 * ARGS keeps its deliberate 5/100 limits at the matcher.
	 *
	 * @since 4.1.1
	 *
	 * @param mixed $value A $_FILES sub-value or entry.
	 *
	 * @return mixed A string is returned as-is; an array becomes a flat list of
	 *               its leaf strings.
	 */
	public static function flattenFilesValue( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}

		return Request::extractLeafValues( $value, self::filesLeafMaxDepth(), self::filesLeafMaxCount() );
	}

	/**
	 * Leaf-count limit for flattening a $_FILES value.
	 *
	 * Leaf extraction otherwise applies the ARGS default of 100, which is a
	 * cost control for a tree PHP does not bound. PHP does bound $_FILES: it
	 * keeps at most ``max_file_uploads`` parts per request. Deriving from that
	 * keeps the limit above anything reachable over HTTP while staying finite
	 * for a $_FILES a plugin rewrote.
	 *
	 * @since 4.1.1
	 *
	 * @return int Maximum leaves to collect.
	 */
	private static function filesLeafMaxCount() {
		$maxUploads = (int) ini_get( 'max_file_uploads' );

		return max( self::FILES_LEAF_COUNT_FLOOR, $maxUploads * 4 );
	}

	/**
	 * Collect one sub-value from every uploaded file.
	 *
	 * Delegates to getFilesSubValue() per field so scan-all inherits the same
	 * null-byte stripping and is_uploaded_file() guard a single-field lookup
	 * gets. Files whose sub-value is unavailable are skipped rather than
	 * contributing a null the matchers would have to defend against.
	 *
	 * @since 4.1.1
	 *
	 * @param Request $request Request object.
	 * @param string  $sub     The sub-selector (name, filename, type, content).
	 *
	 * @return array Sub-values across every uploaded file.
	 */
	private static function getAllFilesSubValues( $request, $sub ) {
		$values = array();

		foreach ( array_keys( $request->getAllFiles() ) as $field ) {
			$value = self::getFilesSubValue( $request, $field, $sub );
			if ( null === $value ) {
				continue;
			}

			$value = self::flattenFilesValue( $value );

			if ( is_array( $value ) ) {
				// A multi or nested input contributes one candidate per part,
				// so a rule tests each filename rather than the array holding
				// them. Merging keeps every field's parts in one flat list.
				$values = array_merge( $values, $value );
				continue;
			}

			$values[] = $value;
		}

		return $values;
	}

	/**
	 * Drop the $_FILES sub-keys the server generated, not the client.
	 *
	 * The tmp_name sub-key is PHP's own temp path — every one of them holds the
	 * literal string "php" (``/tmp/phpA1b2C3``), so leaving it in the bare-entry
	 * value makes ``FILES:<field> contains "php"`` fire on an innocent photo.
	 * A rule author writing that means the filename; they can say so exactly
	 * with FILES:<field>:name. Only client-supplied strings belong here.
	 *
	 * @since 4.1.1
	 *
	 * @param mixed $entry One $_FILES entry.
	 *
	 * @return mixed The entry without its server-generated sub-keys.
	 */
	private static function withoutServerSubKeys( $entry ) {
		if ( ! is_array( $entry ) ) {
			return $entry;
		}

		unset( $entry['tmp_name'] );

		return $entry;
	}

	/**
	 * Parse FILES sub-selector from field name.
	 *
	 * FILES:async-upload:name  => field=async-upload, sub=name
	 * FILES:file:type          => field=file, sub=type
	 * FILES:file:content       => field=file, sub=content
	 * FILES:file               => field=file, sub=null (legacy exists-only)
	 *
	 * @since 3.0.2
	 *
	 * @param string $field The field string (part after first colon in condition name).
	 *
	 * @return array Array with 'field' and 'sub' keys.
	 */
	public static function parseFilesField( $field ) {
		$segments = explode( ':', $field, 2 );
		if ( 2 === count( $segments ) ) {
			return array(
				'field' => self::normalizeFilesFieldKey( $segments[0] ),
				'sub'   => $segments[1],
			);
		}
		return array(
			'field' => self::normalizeFilesFieldKey( $field ),
			'sub'   => null,
		);
	}

	/**
	 * Drop the trailing ``[]`` a rule author copies from a multi-file input.
	 *
	 * ``<input name="doc[]" multiple>`` arrives as $_FILES['doc'] — PHP strips
	 * the brackets when it builds the key. A rule written ``FILES:doc[]``
	 * already resolved, because the trailing pair is peeled off into the
	 * condition's bracket path before FILES ever sees the field; but
	 * ``FILES:doc[]:name`` is not trailing, so the pair stayed glued to the
	 * field and the lookup missed a key that can never exist. Normalising here
	 * makes the two forms agree.
	 *
	 * Only an EMPTY pair is notation. ``doc[0]`` names an index, which FILES
	 * cannot navigate, and is left intact so it resolves to nothing.
	 *
	 * @since 4.1.1
	 *
	 * @param string $field The FILES field segment.
	 *
	 * @return string The $_FILES key the request would actually carry.
	 */
	private static function normalizeFilesFieldKey( $field ) {
		if ( ! is_string( $field ) ) {
			return $field;
		}

		while ( '[]' === substr( $field, -2 ) ) {
			$field = substr( $field, 0, -2 );
		}

		return $field;
	}

	/**
	 * Get a FILES sub-value (name, filename, type, or content).
	 *
	 * @since 3.0.2
	 *
	 * @param Request $request Request object.
	 * @param string  $field   The file field key (e.g. 'async-upload').
	 * @param string  $sub     The sub-selector (name, filename, type, content).
	 *
	 * @return string|null The sub-value or null if not available.
	 */
	public static function getFilesSubValue( $request, $field, $sub ) {
		switch ( $sub ) {
			case 'name':
			case 'filename':
				return $request->getFileName( $field );
			case 'type':
				return $request->getFileType( $field );
			case 'content':
				return $request->getFileContent( $field );
			case 'full_path':
				return $request->getFileFullPath( $field );
			default:
				return null;
		}
	}

	/**
	 * Get all field values from request whose names match a regex pattern.
	 *
	 * @param Request $request    Request object.
	 * @param string  $source     Field source (e.g., ARGS, REQUEST_COOKIES).
	 * @param string  $fieldRegex Regex pattern for field names (without delimiters).
	 *
	 * @return array<string, mixed> Associative array of matching field name => value pairs.
	 */
	private function getFieldValuesByRegex( $request, $source, $fieldRegex ) {
		switch ( $source ) {
			case ConditionSource::ARGS:
				return $request->getMatchingArgs( $fieldRegex );
			case ConditionSource::REQUEST_COOKIES:
				return $request->getMatchingCookies( $fieldRegex );
			case ConditionSource::REQUEST_HEADERS:
				return $request->getMatchingHeaders( $fieldRegex );
			default:
				return array();
		}
	}

	/**
	 * Check whether a source represents a collection of named values.
	 *
	 * Collection sources (ARGS, REQUEST_COOKIES, REQUEST_HEADERS) contain
	 * multiple named fields and support scan-all semantics when no specific
	 * field is given.
	 *
	 * @param string $source Condition source constant.
	 *
	 * @return bool True if the source is a collection.
	 */
	private function isCollectionSource( $source ) {
		return in_array(
			$source,
			array( ConditionSource::ARGS, ConditionSource::REQUEST_COOKIES, ConditionSource::REQUEST_HEADERS ),
			true
		);
	}

	/**
	 * Get all values for a source (scan-all mode).
	 *
	 * @param Request $request Request object.
	 * @param string  $source  Condition source constant.
	 *
	 * @return array Associative array of field name => value pairs.
	 */
	private function getAllSourceValues( $request, $source ) {
		switch ( $source ) {
			case ConditionSource::ARGS:
				return $request->getAllArgs();
			case ConditionSource::REQUEST_COOKIES:
				return $request->getAllCookies();
			case ConditionSource::REQUEST_HEADERS:
				return $request->getAllHeaders();
			default:
				return array();
		}
	}

	/**
	 * Check whether a bracket path contains any regex segments.
	 *
	 * @since 3.0.0
	 *
	 * @param array $bracketPath Array of bracket-path segments.
	 *
	 * @return bool True if at least one segment is a /regex/ pattern.
	 */
	private static function bracketPathHasRegex( array $bracketPath ) {
		foreach ( $bracketPath as $segment ) {
			if ( preg_match( '#^/(.+)/$#', $segment ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Resolve a literal field value then navigate regex-aware bracket path.
	 *
	 * Used when the field name is literal but bracket segments contain /regex/.
	 *
	 * @since 3.0.0
	 *
	 * @param Request $request Request object.
	 * @param array   $parsed  Parsed condition name from Condition::parseNameString().
	 *
	 * @return array Resolved leaf values.
	 */
	private function resolveFieldWithRegexBrackets( Request $request, array $parsed ) {
		$source = $parsed['source'];
		$field  = $parsed['field'];

		if ( null === $field ) {
			return array();
		}

		$rootValue = null;
		switch ( $source ) {
			case ConditionSource::ARGS:
				$rootValue = $request->get( $field );
				if ( null === $rootValue ) {
					$rootValue = $request->post( $field );
				}
				break;
			case ConditionSource::REQUEST_COOKIES:
				$rootValue = $request->cookie( $field );
				break;
			case ConditionSource::REQUEST_HEADERS:
				$rootValue = $request->getHeader( $field );
				break;
			default:
				return array();
		}

		if ( null === $rootValue ) {
			return array();
		}

		return self::navigateBracketPath( $rootValue, $parsed['bracket_path'] );
	}

	/**
	 * Navigate a bracket path into each value from a regex-matched set.
	 *
	 * Each regex-matched value is expected to be an array. The bracket path
	 * segments are traversed into each value. Segments wrapped in /regex/
	 * are treated as regex patterns that match multiple keys at that level.
	 *
	 * @since 3.0.0
	 *
	 * @param array $values      Flat array of matched values.
	 * @param array $bracketPath Array of bracket-path segments.
	 *
	 * @return array Resolved leaf values after bracket navigation.
	 */
	private function navigateBracketPathIntoValues( array $values, array $bracketPath ) {
		$results = array();

		foreach ( $values as $value ) {
			$navigated = self::navigateBracketPath( $value, $bracketPath );
			foreach ( $navigated as $leaf ) {
				$results[] = $leaf;
			}
		}

		return $results;
	}

	/**
	 * Navigate a single value through bracket-path segments.
	 *
	 * Literal segments perform a direct array key lookup. Segments matching
	 * the /regex/ convention iterate over keys at that level.
	 *
	 * @since 3.0.0
	 *
	 * @param mixed $value       The value to navigate into.
	 * @param array $bracketPath Array of bracket-path segments.
	 *
	 * @return array Resolved leaf values (may contain strings or arrays).
	 */
	private static function navigateBracketPath( $value, array $bracketPath ) {
		$current = array( $value );

		foreach ( $bracketPath as $segment ) {
			$next = array();

			if ( preg_match( '#^/(.+)/$#', $segment, $m ) ) {
				$regex = '#^(?:' . str_replace( '#', '\\#', $m[1] ) . ')$#';
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- invalid regex silently skipped.
				if ( false === @preg_match( $regex, '' ) ) {
					return array();
				}

				foreach ( $current as $item ) {
					if ( ! is_array( $item ) ) {
						continue;
					}
					foreach ( $item as $key => $val ) {
						if ( preg_match( $regex, (string) $key ) ) {
							$next[] = $val;
						}
					}
				}
			} else {
				foreach ( $current as $item ) {
					if ( is_array( $item ) && isset( $item[ $segment ] ) ) {
						$next[] = $item[ $segment ];
					}
				}
			}

			if ( empty( $next ) ) {
				return array();
			}

			$current = $next;
		}

		return $current;
	}

	/**
	 * Apply an extra URL-decode pass to resolved ARGS values.
	 *
	 * PHP's $_GET/$_POST parsing performs a single urldecode. This method
	 * applies one additional urldecode to match the double-decode already
	 * used for REQUEST_URI, closing the double-encoding evasion gap.
	 *
	 * @since 3.0.2
	 *
	 * @param array $values Resolved ARGS values (strings or nested arrays).
	 *
	 * @return array Values with one additional URL-decode applied.
	 */
	private static function decodeArgValues( array $values ) {
		return array_map( array( __CLASS__, 'decodeArgValue' ), $values );
	}

	/**
	 * URL-decode a single ARGS value, recursing into arrays.
	 *
	 * Non-string scalars (int, float, bool) are cast to their string form so
	 * the downstream match operators (matchEquals / matchContains / matchRegex
	 * / detectXSS / detectSQLi) see a consistent string type. Without this
	 * cast, JSON-bodied REST requests such as `{"user_id": 1, "role": 5}`
	 * would produce PHP-int leaves that Request::extractLeafValues()
	 * silently drops (the walker collects only is_string() values), so a rule
	 * like `detectSQLi on ARGS:role` would evaluate to false regardless of
	 * payload content. null is coerced to empty string for the same reason.
	 *
	 * @since 3.0.2
	 *
	 * @param mixed $value The value to decode.
	 *
	 * @return mixed Decoded value (string, array, or unchanged object).
	 */
	private static function decodeArgValue( $value ) {
		if ( is_string( $value ) ) {
			return urldecode( $value );
		}

		if ( is_array( $value ) ) {
			return array_map( array( __CLASS__, 'decodeArgValue' ), $value );
		}

		if ( is_bool( $value ) ) {
			return $value ? '1' : '0';
		}

		if ( null === $value ) {
			return '';
		}

		if ( is_int( $value ) || is_float( $value ) ) {
			return (string) $value;
		}

		return $value;
	}

	/**
	 * Get the decoded request URI for condition evaluation.
	 *
	 * Applies urldecode() twice to defend against both single-encoded
	 * and double-encoded URI bypass attempts (e.g., %2F and %252F).
	 *
	 * @param Request $request Request object.
	 *
	 * @return string The decoded URI.
	 */
	private function getDecodedUri( $request ) {
		return urldecode( urldecode( $request->getUri() ) );
	}
}
