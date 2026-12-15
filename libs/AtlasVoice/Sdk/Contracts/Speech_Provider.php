<?php
/**
 * AtlasVoice SDK: the socket every speech provider plugs into.
 *
 * @package AtlasVoice\Sdk
 */

namespace AtlasVoice\Sdk\Contracts;

use AtlasVoice\Sdk\Provider_Capabilities;
use AtlasVoice\Sdk\Result;
use AtlasVoice\Sdk\Speech_Request;
use AtlasVoice\Sdk\Speech_Result;

/**
 * One voice service that turns a piece of text into audio with the
 * customer's own account (Google, OpenAI, ElevenLabs, ...).
 *
 * A provider is given an Http_Transport and its credentials by the host; it
 * stores nothing, checks no licence and calls no platform function. It
 * makes one piece of audio per call: splitting a long text, locking, saving
 * and joining parts is the host's job (in WordPress: the MP3 pipeline).
 *
 * The same rules as the rest of the SDK apply:
 *  - a failure is a result with a stable code (Error_Codes), never an
 *    exception and never a sentence meant for people;
 *  - a credential is never returned, logged or put in an error text.
 *
 * Every provider is held to these rules by
 * AtlasVoice\Sdk\Testing\Provider_Contract_Tests.
 */
interface Speech_Provider {

	/**
	 * The provider's id: lower case letters, digits, '-' or '_', starting
	 * with a letter ("openai", "elevenlabs", "google").
	 *
	 * @return string
	 */
	public function id(): string;

	/**
	 * What this provider can do: the longest text per call, the audio
	 * formats, whether it returns word timing.
	 *
	 * @return Provider_Capabilities
	 */
	public function capabilities(): Provider_Capabilities;

	/**
	 * Makes the audio for one piece of text.
	 *
	 * @param Speech_Request $request What to say and how.
	 *
	 * @return Speech_Result Audio bytes, or an error code.
	 */
	public function synthesize( Speech_Request $request ): Speech_Result;

	/**
	 * The voices this account may use.
	 *
	 * A Result rather than a plain list, so "the key is wrong" is not the
	 * same answer as "there are no voices". On success its data is a list of
	 * AtlasVoice\Sdk\Voice.
	 *
	 * @param string|null $language A language ("en", "en-US") to filter by, or null for all.
	 *
	 * @return Result
	 */
	public function voices( ?string $language = null ): Result;

	/**
	 * Whether the saved credentials work ("is this key good?"), with the
	 * cheapest call the provider has.
	 *
	 * @return Result ok() when they work; otherwise a provider error code.
	 */
	public function check(): Result;
}
