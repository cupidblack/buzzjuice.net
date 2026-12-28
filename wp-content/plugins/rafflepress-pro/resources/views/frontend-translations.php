<?php
// Prevent direct file access
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


	// Translation defaults
	// if (empty($settings->translation_1)) {
	// $settings->translation_1 = __('Total Entries', 'rafflepress-pro');
	// }
	// if (empty($settings->translation_2)) {
	// $settings->translation_2 = __('Your Entries', 'rafflepress-pro');
	// }
	// if (empty($settings->translation_3)) {
	// $settings->translation_3 = __('Log In to Enter this Giveaway:', 'rafflepress-pro');
	// }
	// if (empty($settings->translation_4)) {
	// $settings->translation_4 = __('Enter', 'rafflepress-pro');
	// }
	// if (empty($settings->translation_5)) {
	// $settings->translation_5 = __('Logout', 'rafflepress-pro');
	// }
	// if (empty($settings->translation_6)) {
	// $settings->translation_6 = __('Hi', 'rafflepress-pro');
	// }
	// if (empty($settings->translation_7)) {
	// $settings->translation_7 = __('Ways to Enter', 'rafflepress-pro');
	// }
	// if (empty($settings->translation_8)) {
	// $settings->translation_8 = __('Giveaway Rules & Terms', 'rafflepress-pro');
	// }

	$rp_frontend_translations = array(
		'txt_1'   => __( 'Total Entries', 'rafflepress-pro' ),
		'txt_2'   => __( 'Your Entries', 'rafflepress-pro' ),
		'txt_3'   => __( 'Log In to Enter this Giveaway:', 'rafflepress-pro' ),
		'txt_4'   => __( 'Enter', 'rafflepress-pro' ),
		'txt_5'   => __( 'Logout', 'rafflepress-pro' ),
		'txt_6'   => __( 'Hi', 'rafflepress-pro' ),
		'txt_7'   => __( 'Ways to Enter', 'rafflepress-pro' ),
		'txt_8'   => __( 'Giveaway Rules & Terms', 'rafflepress-pro' ),
		'txt_9'   => __( 'Days', 'rafflepress-pro' ),
		'txt_10'  => __( 'Hours', 'rafflepress-pro' ),
		'txt_11'  => __( 'Remaining', 'rafflepress-pro' ),
		'txt_12'  => __( 'Starts In', 'rafflepress-pro' ),
		'txt_13'  => __( 'Winners', 'rafflepress-pro' ),
		'txt_14'  => __( 'Use Your Email', 'rafflepress-pro' ),
		'txt_15'  => __( 'We need this information to contact you if you win', 'rafflepress-pro' ),
		'txt_16'  => __( 'per referral', 'rafflepress-pro' ),
		'txt_17'  => __( 'per day', 'rafflepress-pro' ),
		'txt_18'  => __( 'come back and earn more in', 'rafflepress-pro' ),
		'txt_19'  => __( 'Left', 'rafflepress-pro' ),
		'txt_20'  => __( 'To start earning entries please log in above.', 'rafflepress-pro' ),
		'txt_21'  => __( 'Share your unique URL:', 'rafflepress-pro' ),
		'txt_22'  => __( 'Yes, Please send me emails.', 'rafflepress-pro' ),
		'txt_23'  => __( 'Join', 'rafflepress-pro' ),
		'txt_24'  => __( 'To get credit for this entry, visit this page.', 'rafflepress-pro' ),
		'txt_25'  => __( 'Visit Page', 'rafflepress-pro' ),
		'txt_26'  => __( 'I Visited!', 'rafflepress-pro' ),
		'txt_27'  => __( 'Get Entry!', 'rafflepress-pro' ),
		'txt_28'  => __( 'Like our Page (optional)', 'rafflepress-pro' ),
		'txt_29'  => __( 'To get credit for this entry, visit our Facebook page. Likes are welcomed, but not required.', 'rafflepress-pro' ),
		'txt_30'  => __( 'To get credit for this entry, Tweet a message.', 'rafflepress-pro' ),
		'txt_31'  => __( 'Step 1', 'rafflepress-pro' ),
		'txt_32'  => __( 'Step 2', 'rafflepress-pro' ),
		'txt_33'  => __( 'Tweet', 'rafflepress-pro' ),
		'txt_34'  => __( "What's the url of the tweet?", 'rafflepress-pro' ),
		'txt_36'  => __( 'Learn how to find the url of the tweet?', 'rafflepress-pro' ),
		'txt_37'  => __( 'I Tweeted!', 'rafflepress-pro' ),
		'txt_38'  => __( 'To get credit for this entry, follow us on X ( Twitter ).', 'rafflepress-pro' ),
		'txt_39'  => __( 'Follow', 'rafflepress-pro' ),
		'txt_40'  => __( "What's your X ( Twitter ) username?", 'rafflepress-pro' ),
		'txt_41'  => __( 'To get credit for this entry, visit our Instagram page. Follows are welcomed, but not required.', 'rafflepress-pro' ),
		'txt_42'  => __( 'Visit us on Instagram', 'rafflepress-pro' ),
		'txt_43'  => __( 'To get credit for this entry, follow us.', 'rafflepress-pro' ),
		'txt_44'  => __( 'Follow us on Pinterest', 'rafflepress-pro' ),
		'txt_45'  => __( "What's your Pinterest username?", 'rafflepress-pro' ),
		'txt_46'  => __( 'To get credit for this entry, visit our YouTube channel.', 'rafflepress-pro' ),
		'txt_47'  => __( 'Visit Channel', 'rafflepress-pro' ),
		'txt_48'  => __( 'To get credit for this entry, answer the question below.', 'rafflepress-pro' ),
		'txt_49'  => __( 'To get credit for this entry, select an answer below.', 'rafflepress-pro' ),
		'txt_50'  => __( 'Submit', 'rafflepress-pro' ),
		'txt_51'  => __( 'Complete', 'rafflepress-pro' ),
		'txt_52'  => __( 'Unlock bonus entries & boost your chances!', 'rafflepress-pro' ),
		'txt_53'  => __( 'Not Using RafflePress Yet?', 'rafflepress-pro' ),
		'txt_54'  => __( 'You have earned', 'rafflepress-pro' ),
		'txt_55'  => __( 'entries through referrals.', 'rafflepress-pro' ),
		'txt_56'  => __( 'Get an extra', 'rafflepress-pro' ),
		'txt_57'  => __( 'entries for anyone that enters via this link.', 'rafflepress-pro' ),
		'txt_58'  => __( 'entry for anyone that enters via this link.', 'rafflepress-pro' ),
		'txt_59'  => __( 'Earn up to', 'rafflepress-pro' ),
		'txt_60'  => __( 'more points by finishing the entries above.', 'rafflepress-pro' ),
		'txt_61'  => __( 'Name', 'rafflepress-pro' ),
		'txt_62'  => __( 'Email', 'rafflepress-pro' ),
		'txt_63'  => __( 'Please Enter Your Name and Email.', 'rafflepress-pro' ),
		'txt_64'  => __( 'Please Enter Your Name.', 'rafflepress-pro' ),
		'txt_65'  => __( 'Please Enter a Valid Email.', 'rafflepress-pro' ),
		'txt_66'  => __( 'Login with', 'rafflepress-pro' ),
		'txt_67'  => __( 'Congratulations, you are signed in. Start earning entries by completing the actions below.', 'rafflepress-pro' ),
		'txt_68'  => __( 'Submit Image', 'rafflepress-pro' ),
		'txt_69'  => __( 'Please Enter Your Answer.', 'rafflepress-pro' ),
		'txt_70'  => __( 'Please Enter A Response.', 'rafflepress-pro' ),
		'txt_71'  => __( 'Please Enter Your Pinterest Username.', 'rafflepress-pro' ),
		'txt_72'  => __( 'Please Enter Your X ( Twitter ) Username.', 'rafflepress-pro' ),
		'txt_73'  => __( 'Please Enter the URL of the Tweet.', 'rafflepress-pro' ),
		'txt_74'  => __( 'Please enter a valid twitter.com url.', 'rafflepress-pro' ),
		'txt_75'  => __( 'Winner', 'rafflepress-pro' ),
		'txt_76'  => __( 'I agree and consent to the Rules and Terms of this Giveaway.', 'rafflepress-pro' ),
		'txt_77'  => __( 'You must agree to the terms to enter this giveaway.', 'rafflepress-pro' ),
		'txt_78'  => __( 'Way to Enter', 'rafflepress-pro' ),
		'txt_79'  => __( 'Follow us on LinkedIn', 'rafflepress-pro' ),
		'txt_80'  => __( 'To get credit for this entry, share this.', 'rafflepress-pro' ),
		'txt_81'  => __( 'Share', 'rafflepress-pro' ),
		'txt_82'  => __( "What's the URL of the shared post?", 'rafflepress-pro' ),
		'txt_83'  => __( 'Learn how to find the url of the post?', 'rafflepress-pro' ),
		'txt_84'  => __( 'I Shared!', 'rafflepress-pro' ),
		'txt_85'  => __( "What's your LinkedIn username?", 'rafflepress-pro' ),
		'txt_86'  => __( 'I Follow!', 'rafflepress-pro' ),
		'txt_87'  => __( 'To get credit for this entry, subscribe to this feed.', 'rafflepress-pro' ),
		'txt_88'  => __( 'Subscribe to Feed', 'rafflepress-pro' ),
		'txt_89'  => __( 'I liked!', 'rafflepress-pro' ),
		'txt_90'  => __( 'Click the Like Button', 'rafflepress-pro' ),
		'txt_91'  => __( 'Confirm', 'rafflepress-pro' ),
		'txt_92'  => __( 'Click the Share Button', 'rafflepress-pro' ),
		'txt_93'  => __( 'I Shared!', 'rafflepress-pro' ),
		'txt_94'  => __( 'Please Choose Your Answer.', 'rafflepress-pro' ),
		'txt_101' => __( 'To get credit for this entry, subscribe to this podcast.', 'rafflepress-pro' ),
		'txt_102' => __( 'Subscribe to Podcast', 'rafflepress-pro' ),
		'txt_103' => __( 'To get credit for this entry, follow us on Twitch.', 'rafflepress-pro' ),
		'txt_104' => __( "What's your Twitch username?", 'rafflepress-pro' ),
		'txt_105' => __( 'Follow us on Twitch', 'rafflepress-pro' ),
		'txt_106' => __( 'Please Enter Your Twitch Username.', 'rafflepress-pro' ),
		'txt_107' => __( 'Please Enter Your LinkedIn Username.', 'rafflepress-pro' ),
		'txt_108' => __( 'Max Referrals', 'rafflepress-pro' ),
		'txt_109' => __( "What's your TikTok username?", 'rafflepress-pro' ),
		'txt_110' => __( 'Follow us on TikTok', 'rafflepress-pro' ),
		'txt_111'  => __( 'Visit us on G2', 'rafflepress-pro' ),
		'txt_112'  => __( 'Visit us on Capterra', 'rafflepress-pro' ),
		'txt_113'  => __( 'Visit us on Trustpilot', 'rafflepress-pro' ),
		'txt_114'  => __( 'To get credit for this entry, visit our G2 page. You can share your Review URL.', 'rafflepress-pro' ),
		'txt_115'  => __( 'To get credit for this entry, visit our Capterra page. You can share your Review URL.', 'rafflepress-pro' ),
		'txt_116'  => __( 'To get credit for this entry, visit our Trustpilot page. You can share your Review URL.', 'rafflepress-pro' ),
		'txt_117'  => __( 'Enter G2 Review URL', 'rafflepress-pro' ),
		'txt_118'  => __( 'Enter Capterra Review URL', 'rafflepress-pro' ),
		'txt_119'  => __( 'Enter Trustpilot Review URL', 'rafflepress-pro' ),
		'txt_120'  => __( 'Please enter a valid Trustpilot Review url.', 'rafflepress-pro' ),
		'txt_121'  => __( 'Please enter a valid Capterra Review url.', 'rafflepress-pro' ),
		'txt_122'  => __( 'Please enter a valid G2 Review url.', 'rafflepress-pro' ),
		'txt_123' => __( 'To get credit(s) for this entry, follow us on WhatsApp.', 'rafflepress-pro' ),
		'txt_124' => __( "What's your WhatsApp number?", 'rafflepress-pro' ),
		'txt_125' => __( 'Follow us on WhatsApp', 'rafflepress-pro' ),
		'txt_126' => __( 'Please Enter Your WhatsApp Phone number.', 'rafflepress-pro' ),
	);

