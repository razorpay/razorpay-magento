<?php

namespace Razorpay\Magento\Controller\Adminhtml\Payment;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultFactory;
use Psr\Log\LoggerInterface;
use Razorpay\Magento\Model\TrackPluginInstrumentation;

class FormDataAnalytics extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Magento_Config::config';

    /**
     * @var TrackPluginInstrumentation
     */
    private $trackPluginInstrumentation;

    /**
     * @var LoggerInterface
     */
    private $logger;

    public function __construct(
        Action\Context $context,
        TrackPluginInstrumentation $trackPluginInstrumentation,
        LoggerInterface $logger
    ) {
        parent::__construct($context);
        $this->trackPluginInstrumentation = $trackPluginInstrumentation;
        $this->logger = $logger;
    }

    public function execute()
    {
        try {
            $requestData = $this->getRequest()->getPostValue();
            $requestData = is_array($requestData) ? $requestData : [$requestData];

            if (!array_key_exists('event', $requestData)
                || is_string($requestData['event']) === false
                || empty($requestData['event'])
            ) {
                throw new \Exception('Empty field passed for event name payload to Instrument');
            }

            if (!array_key_exists('properties', $requestData)
                || (is_array($requestData['properties']) === false
                    && is_string($requestData['properties']) === false)
                || empty($requestData['properties'])
            ) {
                throw new \Exception('Empty field passed for event properties payload to Instrument');
            }

            $event = $requestData['event'];
            $properties = $requestData['properties'];

            $trackResponse['segment'] = $this->trackPluginInstrumentation->rzpTrackSegment($event, $properties);
            $trackResponse['datalake'] = $this->trackPluginInstrumentation->rzpTrackDataLake($event, $properties);
        } catch (\Throwable $e) {
            $this->logger->critical('FormDataAnalytics error: ' . $e->getMessage());
            $trackResponse = ['status' => 'error', 'message' => $e->getMessage()];
        }

        $response = $this->resultFactory->create(ResultFactory::TYPE_JSON);
        $response->setData($trackResponse);
        $response->setHttpResponseCode(200);

        return $response;
    }
}
