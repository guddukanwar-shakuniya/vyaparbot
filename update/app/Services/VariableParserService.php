<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;

class VariableParserService
{
    /**
     * Parse and replace variables in any data structure
     * 
     * @param mixed $data The data to parse (string, array, object)
     * @param array $variables Key-value pairs of variables
     * @return mixed Parsed data with variables replaced
     */
    public function parse($data, array $variables = [])
    {
        if (is_null($data)) {
            return $data;
        }
        
        if (is_string($data)) {
            return $this->parseString($data, $variables);
        }
        
        if (is_array($data)) {
            return $this->parseArray($data, $variables);
        }
        
        if (is_object($data)) {
            return $this->parseObject($data, $variables);
        }
        
        return $data;
    }

    /**
     * Parse a string and replace variables
     * Supports multiple syntaxes:
     * - {{{variable}}} - Standard variable
     * - {{variable}} - Alternative syntax
     * - {{{user.email}}} - Dot notation for nested objects
     */
    protected function parseString(string $string, array $variables): string
    {
        // Support both {{{var}}} and {{var}} syntax
        return preg_replace_callback('/\{?\{\{(.*?)\}\}\}?/', function($matches) use ($variables) {
            $path = trim($matches[1]);
            $value = $this->getValueByPath($variables, $path);
            
            if ($value === null) {
                // Log missing variable for debugging
                Log::debug('Variable not found', ['variable' => $path]);
                return $matches[0]; // Return original placeholder
            }
            
            // Convert arrays/objects to JSON string
            if (is_array($value) || is_object($value)) {
                return json_encode($value);
            }
            
            return (string) $value;
        }, $string);
    }

    /**
     * Parse an array recursively
     */
    protected function parseArray(array $array, array $variables): array
    {
        $result = [];
        foreach ($array as $key => $value) {
            // Parse the key too (in case it contains variables)
            $parsedKey = is_string($key) ? $this->parseString($key, $variables) : $key;
            $result[$parsedKey] = $this->parse($value, $variables);
        }
        return $result;
    }

    /**
     * Parse an object recursively
     */
    protected function parseObject($object, array $variables)
    {
        $array = (array) $object;
        $parsed = $this->parseArray($array, $variables);
        return (object) $parsed;
    }

    /**
     * Get value from array using dot notation path
     * Examples:
     * - "user.name" -> $array['user']['name']
     * - "contacts.0.email" -> $array['contacts'][0]['email']
     * - "body.message" -> $array['body']['message']
     */
    public function getValueByPath(array $array, string $path)
    {
        // Handle empty path
        if (empty($path)) {
            return null;
        }

        $keys = explode('.', $path);
        $value = $array;

        foreach ($keys as $key) {
            // Handle array access with index like "contacts.0"
            if (is_array($value) && isset($value[$key])) {
                $value = $value[$key];
            }
            // Handle object access
            elseif (is_object($value) && isset($value->$key)) {
                $value = $value->$key;
            }
            // Handle array access with numeric index as string
            elseif (is_array($value) && is_numeric($key) && isset($value[(int)$key])) {
                $value = $value[(int)$key];
            }
            else {
                return null;
            }
        }

        return $value;
    }

    /**
     * Set variables from response using mappings
     * 
     * @param array $mappings Array of mappings with 'variableName' and 'responsePath'
     * @param mixed $response The response data (array or object)
     * @return array Extracted variables
     */
    public function extractVariablesFromResponse(array $mappings, $response): array
    {
        $variables = [];
        
        // Convert object to array if needed
        $responseArray = is_object($response) ? (array) $response : $response;
        
        foreach ($mappings as $mapping) {
            // Support multiple naming conventions
            $varName = $mapping['variableName'] ?? $mapping['varName'] ?? $mapping['key'] ?? null;
            $responsePath = $mapping['responsePath'] ?? $mapping['path'] ?? $mapping['value'] ?? null;
            
            if (!$varName || !$responsePath) {
                continue;
            }
            
            // Clean up path (remove 'body.' prefix if present)
            $cleanPath = preg_replace('/^body\./', '', $responsePath);
            
            $value = $this->getValueByPath($responseArray, $cleanPath);
            
            if ($value !== null) {
                $variables[$varName] = $value;
                Log::debug('Extracted variable from response', [
                    'variable' => $varName,
                    'path' => $cleanPath,
                    'value' => $value
                ]);
            }
        }
        
        return $variables;
    }

    /**
     * Extract value from message based on path
     * Special paths:
     * - "body" -> entire message
     * - "body.name" -> try to parse JSON and get name
     * - "length" -> message length
     * - "words" -> word count
     */
    public function extractFromMessage(string $message, string $path)
    {
        // Try to parse as JSON first
        $jsonData = json_decode($message, true);
        
        if ($jsonData && is_array($jsonData)) {
            // If message is JSON, extract using dot notation
            return $this->getValueByPath($jsonData, $path);
        }
        
        // Handle special paths
        switch ($path) {
            case 'body':
            case 'text':
            case 'message':
            case 'content':
                return $message;
                
            case 'length':
            case 'size':
            case 'count':
                return strlen($message);
                
            case 'words':
            case 'word_count':
                return str_word_count($message);
                
            case 'first_word':
                $words = explode(' ', trim($message));
                return $words[0] ?? '';
                
            case 'last_word':
                $words = explode(' ', trim($message));
                $last = end($words);
                return $last !== false ? $last : '';
                
            case 'uppercase':
                return strtoupper($message);
                
            case 'lowercase':
                return strtolower($message);
                
            case 'trim':
                return trim($message);
                
            default:
                // If path starts with "body.", try to extract from JSON
                if (strpos($path, 'body.') === 0) {
                    $jsonPath = substr($path, 5);
                    return $this->getValueByPath($jsonData ?? [], $jsonPath);
                }
                
                return null;
        }
    }

    /**
     * Format a value for display/storage
     */
    public function formatValue($value, string $format = 'string')
    {
        switch ($format) {
            case 'json':
                return json_encode($value, JSON_PRETTY_PRINT);
                
            case 'int':
            case 'integer':
                return intval($value);
                
            case 'float':
            case 'double':
                return floatval($value);
                
            case 'bool':
            case 'boolean':
                return filter_var($value, FILTER_VALIDATE_BOOLEAN);
                
            case 'string':
            default:
                return (string) $value;
        }
    }

    /**
     * Check if a string contains any variables
     */
    public function hasVariables(string $string): bool
    {
        return preg_match('/\{?\{\{(.*?)\}\}\}?/', $string) === 1;
    }

    /**
     * Extract all variable names from a string
     */
    public function extractVariableNames(string $string): array
    {
        preg_match_all('/\{?\{\{(.*?)\}\}\}?/', $string, $matches);
        return $matches[1] ?? [];
    }

    /**
     * Create a variable map from key-value pairs
     */
    public function createVariableMap(array $variables): array
    {
        $map = [];
        foreach ($variables as $key => $value) {
            $map["{{{$key}}}"] = $value;
            $map["{{$key}}"] = $value; // Support both syntaxes
        }
        return $map;
    }
}