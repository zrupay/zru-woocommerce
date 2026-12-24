<?php
/**
 * Zru PHP library (https://github.com/zrupay/zru-php, v1.1.1) adapted to WordPress:
 * requests go through the WordPress HTTP API, with timeouts and error handling.
 */

namespace ZRU;

if ( ! defined( 'ABSPATH' ) ) exit;

require_once('Errors.php');

abstract class Method 
{
    const GET = 'GET';
    const POST = 'POST';
    const PATCH = 'PATCH';
    const DELETE = 'DELETE';
}


/**
 * Class used to connect with the API
 */
class APIRequest
{
    protected $key;             // Response from server
    protected $secret;          // Class resource used when the error raised

    const AUTHORIZATION_HEADER  = 'AppKeys';
    CONST API_URL               = 'api.zrupay.com/v1';
    const CONNECT_TIMEOUT       = 10;  // Seconds to wait while connecting to the API
    const TIMEOUT               = 60;  // Seconds to wait for the whole request

    /**
     * @param string   $key
     * @param string    $secret
     */
    public function __construct($key, $secret)
    {
        $this->key = $key;
        $this->secret = $secret;
    }

    /**
     * @return string
     */
    public function getKey()
    {
        return $this->key;
    }

    /**
     * @return string
     */
    public function getSecret()
    {
        return $this->secret;
    }

    /**
     * The absolute url to send the request
     * 
     * @param string    $path
     *
     * @return String
     */
    private function __getAbsURL ($path)
    {
        return "https://".self::API_URL."{$path}";
    }

    /**
     * Creates the headers to include in the request
     * 
     * @return Array
     */
    private function __getHeaders ()
    {
        $header = self::AUTHORIZATION_HEADER;
        return array(
            "authorization" => "{$header} {$this->key}:{$this->secret}",
            "content-type" => "application/json",
        );
    }

    /**
     * @param string    $method
     * @param string    $status
     * @param string    $path
     * @param           $data
     * @param string    $absUrl
     * @param           $resource
     * @param string    $resourceId
     *
     * @return Array
     */
    private function __request ($method, $status, $path = null, $data = null, $absUrl = null, $resource = null, $resourceId = null) 
    {
        $url = ($absUrl !== null) ? $absUrl : $this->__getAbsURL($path);
        $headers = $this->__getHeaders();

        $args = array(
            'method' => $method,
            'headers' => $headers,
            'timeout' => self::TIMEOUT,
            'redirection' => 0,
        );
        if ($data !== null) {
            $args['body'] = wp_json_encode($data);
        }

        // The WordPress HTTP API only has a total timeout: the connection
        // timeout is set on the cURL handle of this request alone.
        $connectTimeout = function ($handle) {
            if (defined('CURLOPT_CONNECTTIMEOUT')) {
                curl_setopt($handle, CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt
            }
        };
        add_action('http_api_curl', $connectTimeout);
        $response = wp_remote_request($url, $args);
        remove_action('http_api_curl', $connectTimeout);

        if (is_wp_error($response)) {
            throw new InvalidRequestZRUError(
                'Connection error: ' . $response->get_error_message(), // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
                null,
                $resource, // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
                $resourceId // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
            );
        }

        $httpCode = (int) wp_remote_retrieve_response_code($response);
        $result = json_decode(wp_remote_retrieve_body($response));

        if ($httpCode != $status)
        { 
            throw new InvalidRequestZRUError("Error {$httpCode}", $result, $resource, $resourceId); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
        } 
        elseif ($httpCode === 204) 
        {
            return array();
        }
        
        return $result; 
    }

    /**
     * @param string    $path
     * @param           $data
     * @param string    $absUrl
     * @param           $resource
     * @param string    $resourceId
     *
     * @return Array
     */
    public function get ($path = null, $data = null, $absUrl = null, $resource = null, $resourceId = null)
    {
        return $this->__request(Method::GET, 200, $path, $data, $absUrl, $resource, $resourceId);
    }

    /**
     * @param string    $path
     * @param           $data
     * @param string    $absUrl
     * @param           $resource
     * @param string    $resourceId
     *
     * @return Array
     */
    public function patch ($path = null, $data = null, $absUrl = null, $resource = null, $resourceId = null)
    {
        return $this->__request(Method::PATCH, 200, $path, $data, $absUrl, $resource, $resourceId);
    }

    /**
     * @param string    $path
     * @param           $data
     * @param string    $absUrl
     * @param           $resource
     * @param string    $resourceId
     *
     * @return Array
     */
    public function post ($path = null, $data = null, $absUrl = null, $resource = null, $resourceId = null)
    {
        return $this->__request(Method::POST, 201, $path, $data, $absUrl, $resource, $resourceId);
    }

    /**
     * @param string    $path
     * @param           $data
     * @param string    $absUrl
     * @param           $resource
     * @param string    $resourceId
     *
     * @return Array
     */
    public function post200 ($path = null, $data = null, $absUrl = null, $resource = null, $resourceId = null)
    {
        return $this->__request(Method::POST, 200, $path, $data, $absUrl, $resource, $resourceId);
    }

    /**
     * @param string    $path
     * @param           $data
     * @param string    $absUrl
     * @param           $resource
     * @param string    $resourceId
     *
     * @return Array
     */
    public function delete ($path = null, $data = null, $absUrl = null, $resource = null, $resourceId = null)
    {
        return $this->__request(Method::DELETE, 204, $path, $data, $absUrl, $resource, $resourceId);
    }
}