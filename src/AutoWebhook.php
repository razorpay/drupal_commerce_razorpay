<?php

namespace Drupal\drupal_commerce_razorpay;

use Drupal\drupal_commerce_razorpay\Controller\TrackPluginInstrumentation;
use Razorpay\Api\Api;
use Drupal\Core\Url;

class AutoWebhook
{
    protected $supportedWebhookEvents = [
        'payment.authorized' => true,
        'payment.captured'   => true,
        'payment.failed'     => true,
        'refund.created'     => true
    ];

    protected $defaultWebhookEvents = [
        'payment.authorized' => true,
        'payment.captured'   => true,
        'payment.failed'     => true,
        'refund.created'     => true
    ];

    /**
     * Generates the secret used to sign and verify Razorpay webhooks.
     *
     * @return string
     *   A 20 character secret.
     */
    protected function generateWebhookSecret()
    {
        $alphanumericString = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ-=~!@#$%^&*()_+,./<>?;:[]{}|abcdefghijklmnopqrstuvwxyz';

        $secret = '';
        $maxIndex = strlen($alphanumericString) - 1;

        for ($i = 0; $i < 20; $i++)
        {
            $secret .= $alphanumericString[random_int(0, $maxIndex)];
        }

        return $secret;
    }

    public function autoEnableWebhook($key_id, $key_secret)
    {
        try
        {
            $domainIp = gethostbyname(\Drupal::request()->getHost());

            if (!filter_var($domainIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE))
            {
                \Drupal::messenger()->addError(t('Could not enable webhook for localhost'));

                return;
            }

            drupal_flush_all_caches();

            $config_factory = \Drupal::configFactory();
            $config = $config_factory->getEditable('drupal_commerce_razorpay.settings');

            // Always rotate the secret rather than reusing the stored one.
            $webhookSecret = $this->generateWebhookSecret();

            $skip = 0;
            $count = 10;
            $webhookItems= [];
            $webhookExist = false;
            $webhookUrl = Url::fromRoute(
                'commerce_payment.notify',
                ['commerce_payment_gateway' => 'razorpay'],
                ['absolute' => TRUE]
            )->toString();

            $api = new Api($key_id, $key_secret);

            do {
                $options = [
                    'count' => $count,
                    'skip' => $skip
                ];

                $webhooks = $api->webhook->all($options);
                $skip += 10;

                if ($webhooks['count'] > 0)
                {
                    foreach ($webhooks['items'] as $key => $value)
                    {
                        $webhookItems[] = $value;
                    }
                }
            } while ( $webhooks['count'] === $count);

            $requestBody = [
                'url'    => $webhookUrl,
                'active' => true,
                'events' => $this->defaultWebhookEvents,
                'secret' => $webhookSecret,
            ];

            if (count($webhookItems) > 0)
            {
                foreach ($webhookItems as $key => $value)
                {
                    if ($value['url'] === $webhookUrl)
                    {
                        foreach ($value['events'] as $evntkey => $evntval)
                        {
                            if (($evntval == 1) and
                                (in_array($evntkey, $this->supportedWebhookEvents) === true))
                            {
                                $this->defaultWebhookEvents[$evntkey] =  true;
                            }
                        }
                        $webhookExist  = true;
                        $webhookId     = $value['id'];
                    }
                }
            }

            $webhookProperties = [
                'page_url'       => $_SERVER['REQUEST_SCHEME'] . '://' . $_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI'],
                'prev_page_url'  => $_SERVER['HTTP_REFERER'],
                'events_selected'     => $this->defaultWebhookEvents,
            ];

            if ($webhookExist)
            {
                //updating webhook
                $trackObject = $this->newTrackPluginInstrumentation($key_id, $key_secret);
                $trackObject->rzpTrackDataLake('autowebhook.updated', $webhookProperties);

                \Drupal::logger('RazorpayAutoWebhook')->info('Updating razorpay webhook');
                $webhook = $api->webhook->edit($requestBody, $webhookId);
            }
            else
            {
                //creating webhook
                $trackObject = $this->newTrackPluginInstrumentation($key_id, $key_secret);
                $trackObject->rzpTrackDataLake('autowebhook.created', $webhookProperties);

                \Drupal::logger('RazorpayAutoWebhook')->info('Creating razorpay webhook');
                $webhook = $api->webhook->create($requestBody);
            }

            // Persist only after Razorpay accepted the secret, so our copy and
            // the value Razorpay signs with never diverge.
            $config->set('razorpay_flags', [
                'webhook_secret' => $webhookSecret,
                'webhook_enable_at' => time()
            ])->save();

            return $webhook;
        }
        catch (\Exception $exception)
        {
            \Drupal::messenger()->addError(t('RazorpayAutoWebhook: ' . $exception->getMessage()));
            \Drupal::logger('RazorpayAutoWebhook')->error($exception->getMessage());
        }
    }

    public function newTrackPluginInstrumentation($key_id, $key_secret)
    {
        $api = new Api($key_id, $key_secret);
        $key = $key_id;

        return new TrackPluginInstrumentation($api, $key);
    }
}
