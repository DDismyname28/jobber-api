<?php

namespace WashWindowApp;

use GuzzleHttp\Client;

class JobberService {
  private $client;
  private $token;

  public function __construct() {
    $this->client = new Client(['base_uri' => 'https://api.getjobber.com/api/graphql']);
    $accessToken = get_option('jobber_access_token');
    $this->token = $accessToken ? 'Bearer ' . $accessToken : null;
  }

  public function createClient(array $data = []): array {
    try {
      $client = null;
      $after = null;

      // Sanitize input
      $email = sanitize_email($data['email'] ?? '');
      $firstName = sanitize_text_field($data['firstName'] ?? '');
      $lastName = sanitize_text_field($data['lastName'] ?? '');
      $companyName = sanitize_text_field($data['companyName'] ?? '');
      $phone = sanitize_text_field($data['phone'] ?? '');
      $addressLine1 = sanitize_text_field($data['address'] ?? '');
      $city = sanitize_text_field($data['city'] ?? '');
      $state = sanitize_text_field($data['state'] ?? '');
      $postalCode = sanitize_text_field($data['zip_code'] ?? '');

      // Step 1: Lookup email
      do {
        $query = <<<GQL
        query(\$after: String) {
          clientEmails(first: 50, after: \$after) {
            nodes {
              address
              client { id firstName lastName }
            }
            pageInfo {
              hasNextPage
              endCursor
            }
          }
        }
        GQL;

        $lookup = $this->client->post('', [
          'headers' => $this->headers(),
          'json' => [
            'query' => $query,
            'variables' => ['after' => $after],
          ],
        ]);

        $lookupResult = json_decode($lookup->getBody(), true);

        if (!empty($lookupResult['errors'])) {
          return [
            'success' => false,
            'message' => 'GraphQL error during clientEmails lookup',
            'rawResponse' => $lookupResult,
          ];
        }

        $emails = $lookupResult['data']['clientEmails']['nodes'] ?? [];
        foreach ($emails as $node) {
          if (strcasecmp($node['address'], $email) === 0) {
            $client = $node['client'];
            break 2;
          }
        }

        $pageInfo = $lookupResult['data']['clientEmails']['pageInfo'] ?? [];
        $after = $pageInfo['hasNextPage'] ? $pageInfo['endCursor'] : null;
      } while ($after && !$client);

      // Step 2: Return if found
      if ($client) {
        return [
          'success' => true,
          'exists' => true,
          'clientId' => $client['id'],
          'firstName' => $client['firstName'],
          'lastName' => $client['lastName'],
        ];
      }

      // Step 3: Create new client
      $mutation = <<<GQL
        mutation CreateClient(\$input: ClientCreateInput!) {
          clientCreate(input: \$input) {
            client {
              id
              firstName
              lastName
              companyName
            }
          }
        }
      GQL;

      $payload = [
        'firstName' => $firstName,
        'lastName' => $lastName,
        'companyName' => $companyName,
        'emails' => [
          ['address' => $email]
        ],
        'phones' => [
          ['number' => $phone]
        ],
        'billingAddress' => [
          'street1' => $addressLine1,
          'city' => $city,
          'province' => $state,
          'postalCode' => $postalCode,
        ],
        'receivesReminders' => true,
        'receivesFollowUps' => true,
        'receivesQuoteFollowUps' => true,
        'receivesInvoiceFollowUps' => true,
        'receivesReviewRequests' => true,
      ];

      $create = $this->client->post('', [
        'headers' => $this->headers(),
        'json' => [
          'query' => $mutation,
          'variables' => ['input' => $payload],
        ],
      ]);

      $createResult = json_decode($create->getBody(), true);

      if (!empty($createResult['errors'])) {
        return [
          'success' => false,
          'message' => 'GraphQL error during client creation',
          'rawResponse' => $createResult,
        ];
      }

      $newClient = $createResult['data']['clientCreate']['client'] ?? null;

      return [
        'success' => true,
        'exists' => false,
        'message' => 'Created a new client',
        'clientId' => $newClient['id'],
        'firstName' => $newClient['firstName'],
        'lastName' => $newClient['lastName'],
        'companyName' => $newClient['companyName'],
        'rawResponse' => $createResult,
      ];
    } catch (\Exception $e) {
      return [
        'success' => false,
        'message' => 'Client email lookup or creation exception',
        'details' => $e->getMessage(),
      ];
    }
  }

  private function headers(): array {
    return [
      'Authorization' => $this->token,
      'Content-Type' => 'application/json',
      'X-JOBBER-GRAPHQL-VERSION' => '2025-01-20'
    ];
  }

  public function handleSubmission(array $data): array {
    if (!$this->token) {
      return ['success' => false, 'message' => 'Missing Jobber access token'];
    }

    $required = ['firstName', 'lastName', 'email', 'phone', 'companyName'];
    foreach ($required as $field) {
      if (empty($data[$field])) {
        return ['success' => false, 'message' => "Missing required field: $field"];
      }
    }

    $clientResult = $this->createClient($data);
    if ((!$clientResult['success']) || ($clientResult['success'] && $clientResult['exists'] == true)) {
      return $clientResult;
    }

    $requestResult = $this->createRequestWithDetails($data, $clientResult['clientId']);

    return [
      'success' => $requestResult['success'],
      'data' => [
        'clientId' => $clientResult['clientId'],
        'requestId' => $requestResult['requestId'] ?? null,
        'status' => $requestResult['status'] ?? null,
        'rawResponse' => $requestResult['rawResponse'] ?? null,
        'rawInput' => $data,
        'clientCreated' => $clientResult
      ]
    ];
  }


  public function createRequestWithDetails(array $data, string $clientId): array {
    try {
      // Step 1: Create Property
      $propertyMutation = <<<GQL
        mutation CreateProperty(\$clientId: EncodedId!, \$input: PropertyCreateInput!) {
          propertyCreate(clientId: \$clientId, input: \$input) {
            properties {
              id
            }
            userErrors {
              message
              path
            }
          }
        }
      GQL;

      $propertyPayload = [
        'clientId' => $clientId,
        'input' => [
          'properties' => [[
            'name' => 'Primary Property',
            'address' => [
              'street1' => sanitize_text_field($data['street'] ?? ''),
              'city' => sanitize_text_field($data['city'] ?? ''),
              'province' => sanitize_text_field($data['state'] ?? ''),
              'country' => 'PH',
              'postalCode' => sanitize_text_field($data['zip'] ?? ''),
            ]
          ]]
        ]
      ];


      $propertyResponse = $this->client->post('', [
        'headers' => $this->headers(),
        'json' => ['query' => $propertyMutation, 'variables' => $propertyPayload],
      ]);

      $propertyResult = json_decode($propertyResponse->getBody(), true);
      $properties = $propertyResult['data']['propertyCreate']['properties'] ?? [];
      $propertyId = $properties[0]['id'] ?? null;

      if (!$propertyId) {
        return [
          'success' => false,
          'message' => 'Failed to create property',
          'rawResponse' => $propertyResult,
        ];
      }

      // Step 2: Create Request
      $requestMutation = <<<GQL
        mutation CreateRequest(\$input: RequestCreateInput!) {
          requestCreate(input: \$input) {
            request {
              id
            }
            userErrors {
              message
              path
            }
          }
        }
      GQL;

      $requestPayload = [
        'input' => [
          'clientId' => $clientId,
          'propertyId' => $propertyId,
          'title' => 'Window Cleaning Request',
          'requestDetails' => [
            'form' => [
              'sections' => [[
                'label' => 'Job Details',
                'items' => array_filter([
                  [
                    'label' => 'Description',
                    'answerText' => sanitize_text_field($data['description'] ?? ''),
                  ],
                  [
                    'label' => 'Arrival Time',
                    'answerText' => implode(', ', $data['arrivalTimes'] ?? []),
                  ],
                  [
                    'label' => 'Start Date',
                    'answerText' => $data['date1'] ?? '',
                  ],
                  [
                    'label' => 'End Date',
                    'answerText' => $data['date2'] ?? '',
                  ],
                  [
                    'label' => 'Scope',
                    'answerText' => $data['scope'] ?? '',
                  ],
                  [
                    'label' => 'Window Count',
                    'answerText' => $data['windowCount'] ?? '',
                  ],
                ], fn($f) => !empty($f['answerText']))
              ]]
            ]
          ]
        ]
      ];


      $requestResponse = $this->client->post('', [
        'headers' => $this->headers(),
        'json' => ['query' => $requestMutation, 'variables' => $requestPayload],
      ]);

      $requestResult = json_decode($requestResponse->getBody(), true);
      $request = $requestResult['data']['requestCreate']['request'] ?? null;

      if (!$request) {
        return [
          'success' => false,
          'message' => 'Failed to create request',
          'rawResponse' => $requestResult,
        ];
      }

      return [
        'success' => true,
        'message' => 'Request created successfully',
        'requestId' => $request['id'],
        'rawResponse' => $requestResult,
      ];
    } catch (\Exception $e) {
      return [
        'success' => false,
        'message' => 'Request creation exception',
        'details' => $e->getMessage(),
      ];
    }
  }
}
