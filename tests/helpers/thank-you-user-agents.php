<?php
/**
 * Request user agents for the thank-you bot gate tests (spec 031).
 *
 * @package ClickTrail
 */

if ( ! class_exists( 'ClickTrail_Test_User_Agents', false ) ) {
	/**
	 * Published crawler / link-preview user agents and real buyer browsers.
	 */
	final class ClickTrail_Test_User_Agents {
		/**
		 * Published user agents of the default crawler and link-preview fetchers, keyed by the token each must match.
		 *
		 * @return array<string,array{string,string}>
		 */
		public static function bots(): array {
			return array(
				'googlebot'           => array( 'googlebot', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)' ),
				'bingbot'             => array( 'bingbot', 'Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)' ),
				'applebot'            => array( 'applebot', 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_5) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/13.1.1 Safari/605.1.15 (Applebot/0.1; +http://www.apple.com/go/applebot)' ),
				'facebookexternalhit' => array( 'facebookexternalhit', 'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)' ),
				'twitterbot'          => array( 'twitterbot', 'Twitterbot/1.0' ),
				'linkedinbot'         => array( 'linkedinbot', 'LinkedInBot/1.0 (compatible; Mozilla/5.0; Apache-HttpClient +http://www.linkedin.com)' ),
				'slackbot'            => array( 'slackbot', 'Slackbot-LinkExpanding 1.0 (+https://api.slack.com/robots)' ),
				'telegrambot'         => array( 'telegrambot', 'TelegramBot (like TwitterBot)' ),
				'discordbot'          => array( 'discordbot', 'Mozilla/5.0 (compatible; Discordbot/2.0; +https://discordapp.com)' ),
				'skypeuripreview'     => array( 'skypeuripreview', 'Mozilla/5.0 (Windows NT 6.1; WOW64) SkypeUriPreview Preview/0.5' ),
			);
		}

		/**
		 * Real buyers' browsers, including the in-app browsers of Facebook, Instagram and LINE.
		 *
		 * @return array<string,array{string}>
		 */
		public static function buyers(): array {
			return array(
				'desktop chrome'      => array( 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36' ),
				'desktop safari'      => array( 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15' ),
				'iphone safari'       => array( 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1' ),
				'android chrome'      => array( 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.6778.81 Mobile Safari/537.36' ),
				'facebook ios app'    => array( 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 [FBAN/FBIOS;FBAV/442.0.0.38.112;FBBV/551123456;FBDV/iPhone15,2;FBMD/iPhone;FBSN/iOS;FBSV/17.1;FBSS/3;FBCR/;FBID/phone;FBLC/en_US;FBOP/80]' ),
				'facebook android'    => array( 'Mozilla/5.0 (Linux; Android 13; SM-S911B Build/TP1A.220624.014; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/119.0.6045.163 Mobile Safari/537.36 [FB_IAB/FB4A;FBAV/442.0.0.33.113;]' ),
				'instagram ios app'   => array( 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 Instagram 307.0.0.34.111 (iPhone15,2; iOS 17_1; en_US; en; scale=3.00; 1179x2556; 532277011)' ),
				'instagram android'   => array( 'Mozilla/5.0 (Linux; Android 14; Pixel 8 Build/AP1A.240505.005; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/124.0.6367.179 Mobile Safari/537.36 Instagram 330.0.0.40.92 Android (34/14; 420dpi; 1080x2400; Google; Pixel 8; shiba; shiba; en_US; 598323397)' ),
				'line ios app'        => array( 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 Safari Line/13.20.0' ),
				'line android app'    => array( 'Mozilla/5.0 (Linux; Android 13; SM-G991B Build/TP1A.220624.014; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/118.0.5993.111 Mobile Safari/537.36 Line/13.19.1/IAB' ),
			);
		}
	}
}
