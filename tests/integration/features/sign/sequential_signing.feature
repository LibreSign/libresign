Feature: sequential-signing
  Background:
    Given as user "admin"
    And run the command "config:app:set libresign signing_mode --value=sync --type=string" with result code 0
    And run the command "libresign:install --use-local-cert --java" with result code 0
    And run the command "libresign:install --use-local-cert --jsignpdf" with result code 0
    And run the command "libresign:install --use-local-cert --pdftk" with result code 0
    And run the command "libresign:configure:openssl --cn=Common\ Name" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/identify_methods"
      | value | (string){"factors":[{"name":"account","enabled":true,"requirement":"required","signatureMethods":{"clickToSign":{"enabled":true}}}]} |
    And the response should have a status code 200

  Scenario: Parallel signing - all signers can sign immediately
    Given user "signer1" exists
    And user "signer2" exists
    When sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]},{"identifyMethods":[{"method":"account","value":"signer2"}]}] |
      | name | Parallel Document |
    Then the response should have a status code 200
    And as user "signer1"
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And the response should have a status code 200
    And fetch field "(SIGN_REQUEST_UUID_1)ocs.data.data.0.signers.0.sign_request_uuid" from previous JSON response
    When sending "post" to ocs "/apps/libresign/api/v1/sign/uuid/<SIGN_REQUEST_UUID_1>"
      | method | clickToSign |
    Then the response should have a status code 200
    And as user "signer2"
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And the response should have a status code 200
    And fetch field "(SIGN_REQUEST_UUID_2)ocs.data.data.0.signers.1.sign_request_uuid" from previous JSON response
    When sending "post" to ocs "/apps/libresign/api/v1/sign/uuid/<SIGN_REQUEST_UUID_2>"
      | method | clickToSign |
    Then the response should have a status code 200

  Scenario: Sequential signing - only first signer can sign initially
    Given user "signer1" exists
    And user "signer2" exists
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/signature_flow"
      | value | ordered_numeric |
    And the response should have a status code 200
    When sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}],"signingOrder":1},{"identifyMethods":[{"method":"account","value":"signer2"}],"signingOrder":2}] |
      | name | Sequential Document |
    Then the response should have a status code 200
    # Signer2 should NOT see the file yet (their sign_request is in DRAFT status)
    Given as user "signer2"
    When sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                        | value |
      | (jq).ocs.data.data\|length | 0     |
    # Signer1 can see and sign the document
    Given as user "signer1"
    When sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should have a status code 200
    And fetch field "(SIGN_REQUEST_UUID_1)ocs.data.data.0.signers.0.sign_request_uuid" from previous JSON response
    When sending "post" to ocs "/apps/libresign/api/v1/sign/uuid/<SIGN_REQUEST_UUID_1>"
      | method | clickToSign |
    Then the response should have a status code 200
    # After signer1 signs, signer2 should now see the file and be able to sign
    Given as user "signer2"
    When sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should have a status code 200
    And fetch field "(SIGN_REQUEST_UUID_2)ocs.data.data.0.signers.1.sign_request_uuid" from previous JSON response
    When sending "post" to ocs "/apps/libresign/api/v1/sign/uuid/<SIGN_REQUEST_UUID_2>"
      | method | clickToSign |
    Then the response should have a status code 200

  Scenario: Removing one of two first-order signers preserves the next order
    Given user "signer1" exists
    And user "signer2" exists
    And user "signer3" exists
    And as user "admin"
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/signature_flow"
      | value | ordered_numeric |
    And the response should have a status code 200
    When sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}],"signingOrder":1},{"identifyMethods":[{"method":"account","value":"signer2"}],"signingOrder":1},{"identifyMethods":[{"method":"account","value":"signer3"}],"signingOrder":2}] |
      | name | Sequential removal |
    Then the response should have a status code 200
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(FILE_ID)ocs.data.data.0.id" from previous JSON response
    And fetch field "(REMOVE_SIGNER_ID)ocs.data.data.0.signers.1.signRequestId" from previous JSON response
    And reset notifications of user "signer3"
    When sending "delete" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/<REMOVE_SIGNER_ID>"
    Then the response should have a status code 200
    Given as user "signer3"
    When sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                         | value |
      | (jq).ocs.data.data\|length | 0     |
    When sending "get" to ocs "/apps/notifications/api/v2/notifications"
    Then the response should be a JSON array with the following mandatory values
      | key           | value |
      | (jq).ocs.data | []    |
    Given as user "signer1"
    When sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should have a status code 200
    And fetch field "(FIRST_SIGNER_UUID)ocs.data.data.0.signers.0.sign_request_uuid" from previous JSON response
    When sending "post" to ocs "/apps/libresign/api/v1/sign/uuid/<FIRST_SIGNER_UUID>"
      | method | clickToSign |
    Then the response should have a status code 200
    Given as user "signer3"
    When sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                         | value |
      | (jq).ocs.data.data\|length | 1     |
    When sending "get" to ocs "/apps/notifications/api/v2/notifications"
    Then the response should be a JSON array with the following mandatory values
      | key                    | value |
      | (jq).ocs.data\|length | 1     |

  @api
  Scenario: Every signer signs all documents of an envelope signed in background
    Given user "signer1" exists
    And user "signer2" exists
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/signature_flow"
      | value | ordered_numeric |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/worker_config"
      | value | (string){"worker_type":"external","parallel_workers":4} |
    And the response should have a status code 200
    And run the command "config:app:set libresign signing_mode --value=async --type=string" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | files | [{"base64":"<SMALL_VALID_PDF_BASE64>","name":"Doc1.pdf"},{"base64":"<SMALL_VALID_PDF_BASE64>","name":"Doc2.pdf"}] |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}],"signingOrder":1},{"identifyMethods":[{"method":"account","value":"signer2"}],"signingOrder":2}] |
      | name | Package for two signers |
      | status | 1 |
    And the response should have a status code 200
    And as user "signer1"
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(SIGN_REQUEST_UUID)ocs.data.data.0.signers.0.sign_request_uuid" from previous JSON response
    When sending "post" to ocs "/apps/libresign/api/v1/sign/uuid/<SIGN_REQUEST_UUID>"
      | method | clickToSign |
      | async | true |
    Then the response should have a status code 200
    # The first job queues one job per document
    When run the command "background-job:worker --once 'OCA\Libresign\BackgroundJob\SignFileJob'" with result code 0
    And run the command "background-job:worker --once 'OCA\Libresign\BackgroundJob\SignSingleFileJob'" with result code 0
    And run the command "background-job:worker --once 'OCA\Libresign\BackgroundJob\SignSingleFileJob'" with result code 0
    And as user "signer2"
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(SIGN_REQUEST_UUID)ocs.data.data.0.signers.1.sign_request_uuid" from previous JSON response
    When sending "post" to ocs "/apps/libresign/api/v1/sign/uuid/<SIGN_REQUEST_UUID>"
      | method | clickToSign |
      | async | true |
    Then the response should have a status code 200
    # The first job queues one job per document
    When run the command "background-job:worker --once 'OCA\Libresign\BackgroundJob\SignFileJob'" with result code 0
    And run the command "background-job:worker --once 'OCA\Libresign\BackgroundJob\SignSingleFileJob'" with result code 0
    And run the command "background-job:worker --once 'OCA\Libresign\BackgroundJob\SignSingleFileJob'" with result code 0
    And run the command "config:app:set libresign signing_mode --value=sync --type=string" with result code 0
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should be a JSON array with the following mandatory values
      | key                                                                      | value |
      | (jq).ocs.data.data[0].status                                             | 3     |
      | (jq)[.ocs.data.data[0].signers[] \| select(.signed != null)] \| length | 2     |

  @api
  Scenario: Signers of an envelope created in one request sign in the requested order
    Given user "signer1" exists
    And user "signer2" exists
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/signature_flow"
      | value | ordered_numeric |
    And the response should have a status code 200
    When sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | files | [{"base64":"<SMALL_VALID_PDF_BASE64>","name":"Doc1.pdf"},{"base64":"<SMALL_VALID_PDF_BASE64>","name":"Doc2.pdf"}] |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}],"signingOrder":1},{"identifyMethods":[{"method":"account","value":"signer2"}],"signingOrder":2}] |
      | name | Ordered package |
      | status | 1 |
    Then the response should have a status code 200
    # The second signer waits: nothing to sign and no notification yet
    Given as user "signer2"
    When sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                        | value |
      | (jq).ocs.data.data\|length | 0     |
    When sending "get" to ocs "/apps/notifications/api/v2/notifications"
    Then the response should be a JSON array with the following mandatory values
      | key                   | value |
      | (jq).ocs.data\|length | 0     |
    # The first signer is called right away
    Given as user "signer1"
    When sending "get" to ocs "/apps/notifications/api/v2/notifications"
    Then the response should be a JSON array with the following mandatory values
      | key                   | value |
      | (jq).ocs.data\|length | 1     |

  @api
  Scenario: An envelope that could not be signed stays pending until the signer retries
    Given user "signer1" exists
    And user "signer2" exists
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/signature_flow"
      | value | ordered_numeric |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | files | [{"base64":"<SMALL_VALID_PDF_BASE64>","name":"Doc1.pdf"},{"base64":"<SMALL_VALID_PDF_BASE64>","name":"Doc2.pdf"}] |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}],"signingOrder":1},{"identifyMethods":[{"method":"account","value":"signer2"}],"signingOrder":2}] |
      | name | Package to retry |
      | status | 1 |
    And the response should have a status code 200
    # The timestamp server is unreachable, so no document can be signed
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/tsa_settings"
      | value | (string){"url":"http://127.0.0.1:9/tsr","policy_oid":"","auth_type":"none","username":""} |
    And the response should have a status code 200
    And as user "signer1"
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(SIGN_REQUEST_UUID)ocs.data.data.0.signers.0.sign_request_uuid" from previous JSON response
    When sending "post" to ocs "/apps/libresign/api/v1/sign/uuid/<SIGN_REQUEST_UUID>"
      | method | clickToSign |
    Then the response should have a status code 422
    # The second signer still waits
    Given as user "signer2"
    When sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should be a JSON array with the following mandatory values
      | key                        | value |
      | (jq).ocs.data.data\|length | 0     |
    # Once the timestamp server is out of the way, the same signer can finish
    Given as user "admin"
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/tsa_settings"
      | value | (string){"url":"","policy_oid":"","auth_type":"none","username":""} |
    And the response should have a status code 200
    And as user "signer1"
    When sending "post" to ocs "/apps/libresign/api/v1/sign/uuid/<SIGN_REQUEST_UUID>"
      | method | clickToSign |
    Then the response should have a status code 200
    Given as user "signer2"
    When sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should be a JSON array with the following mandatory values
      | key                        | value |
      | (jq).ocs.data.data\|length | 1     |

  @api
  Scenario: An envelope signed in background releases the next signer after its last document
    Given user "signer1" exists
    And user "signer2" exists
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/signature_flow"
      | value | ordered_numeric |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/worker_config"
      | value | (string){"worker_type":"external","parallel_workers":4} |
    And the response should have a status code 200
    And run the command "config:app:set libresign signing_mode --value=async --type=string" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | files | [{"base64":"<SMALL_VALID_PDF_BASE64>","name":"Doc1.pdf"},{"base64":"<SMALL_VALID_PDF_BASE64>","name":"Doc2.pdf"}] |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}],"signingOrder":1},{"identifyMethods":[{"method":"account","value":"signer2"}],"signingOrder":2}] |
      | name | Package in background |
      | status | 1 |
    And the response should have a status code 200
    And as user "signer1"
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(SIGN_REQUEST_UUID)ocs.data.data.0.signers.0.sign_request_uuid" from previous JSON response
    When sending "post" to ocs "/apps/libresign/api/v1/sign/uuid/<SIGN_REQUEST_UUID>"
      | method | clickToSign |
      | async | true |
    Then the response should have a status code 200
    # The first job queues one job per document
    When run the command "background-job:worker --once 'OCA\Libresign\BackgroundJob\SignFileJob'" with result code 0
    And run the command "background-job:worker --once 'OCA\Libresign\BackgroundJob\SignSingleFileJob'" with result code 0
    And as user "signer2"
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should be a JSON array with the following mandatory values
      | key                        | value |
      | (jq).ocs.data.data\|length | 0     |
    When run the command "background-job:worker --once 'OCA\Libresign\BackgroundJob\SignSingleFileJob'" with result code 0
    And run the command "config:app:set libresign signing_mode --value=sync --type=string" with result code 0
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should be a JSON array with the following mandatory values
      | key                        | value |
      | (jq).ocs.data.data\|length | 1     |

  Scenario: An earlier signer added after sending goes first, wherever it is listed
    Given user "seq-alex" exists
    And user "seq-riley" exists
    And reset notifications of user "seq-alex"
    And reset notifications of user "seq-riley"
    And as user "admin"
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/signature_flow"
      | value | ordered_numeric |
    And the response should have a status code 200
    When sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"seq-riley"}],"signingOrder":2}] |
      | name | Earlier signer added |
    Then the response should have a status code 200
    And fetch field "(FILE_UUID)ocs.data.uuid" from previous JSON response
    Given as user "seq-riley"
    When sending "get" to ocs "/apps/notifications/api/v2/notifications"
    Then the response should be a JSON array with the following mandatory values
      | key                   | value |
      | (jq).ocs.data\|length | 1     |
    And reset notifications of user "seq-riley"
    Given as user "admin"
    When sending "patch" to ocs "/apps/libresign/api/v1/request-signature"
      | uuid | <FILE_UUID> |
      | status | 1 |
      | signers | [{"identifyMethods":[{"method":"account","value":"seq-riley"}],"signingOrder":2},{"identifyMethods":[{"method":"account","value":"seq-alex"}],"signingOrder":1}] |
    Then the response should have a status code 200
    Given as user "seq-riley"
    When sending "get" to ocs "/apps/notifications/api/v2/notifications"
    Then the response should be a JSON array with the following mandatory values
      | key                   | value |
      | (jq).ocs.data\|length | 0     |
    Given as user "seq-alex"
    When sending "get" to ocs "/apps/notifications/api/v2/notifications"
    Then the response should be a JSON array with the following mandatory values
      | key                   | value |
      | (jq).ocs.data\|length | 1     |
    Given as user "seq-alex"
    When sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should have a status code 200
    And fetch field "(SIGN_UUID)(jq).ocs.data.data[0].signers[]|select(.me).sign_request_uuid" from previous JSON response
    When sending "post" to ocs "/apps/libresign/api/v1/sign/uuid/<SIGN_UUID>"
      | method | clickToSign |
    Then the response should have a status code 200
    Given as user "seq-riley"
    When sending "get" to ocs "/apps/notifications/api/v2/notifications"
    Then the response should be a JSON array with the following mandatory values
      | key                   | value |
      | (jq).ocs.data\|length | 1     |
    Given as user "seq-riley"
    When sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should have a status code 200
    And fetch field "(SIGN_UUID)(jq).ocs.data.data[0].signers[]|select(.me).sign_request_uuid" from previous JSON response
    When sending "post" to ocs "/apps/libresign/api/v1/sign/uuid/<SIGN_UUID>"
      | method | clickToSign |
    Then the response should have a status code 200

  Scenario: A new signing order saved as draft waits until the request is sent
    Given user "seq-dana" exists
    And user "seq-eli" exists
    And reset notifications of user "seq-dana"
    And reset notifications of user "seq-eli"
    And as user "admin"
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/signature_flow"
      | value | ordered_numeric |
    And the response should have a status code 200
    When sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"seq-dana"}],"signingOrder":1},{"identifyMethods":[{"method":"account","value":"seq-eli"}],"signingOrder":2}] |
      | name | Reordered request |
    Then the response should have a status code 200
    And fetch field "(FILE_UUID)ocs.data.uuid" from previous JSON response
    Given as user "admin"
    When sending "patch" to ocs "/apps/libresign/api/v1/request-signature"
      | uuid | <FILE_UUID> |
      | status | 0 |
      | signers | [{"identifyMethods":[{"method":"account","value":"seq-dana"}],"signingOrder":2},{"identifyMethods":[{"method":"account","value":"seq-eli"}],"signingOrder":1}] |
    Then the response should have a status code 200
    Given as user "seq-eli"
    When sending "get" to ocs "/apps/notifications/api/v2/notifications"
    Then the response should be a JSON array with the following mandatory values
      | key                   | value |
      | (jq).ocs.data\|length | 0     |
    Given as user "seq-eli"
    When sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should be a JSON array with the following mandatory values
      | key                        | value |
      | (jq).ocs.data.data\|length | 0     |
    Given as user "admin"
    When sending "patch" to ocs "/apps/libresign/api/v1/request-signature"
      | uuid | <FILE_UUID> |
      | status | 1 |
      | signers | [{"identifyMethods":[{"method":"account","value":"seq-dana"}],"signingOrder":2},{"identifyMethods":[{"method":"account","value":"seq-eli"}],"signingOrder":1}] |
    Then the response should have a status code 200
    Given as user "seq-eli"
    When sending "get" to ocs "/apps/notifications/api/v2/notifications"
    Then the response should be a JSON array with the following mandatory values
      | key                   | value |
      | (jq).ocs.data\|length | 1     |
    Given as user "seq-eli"
    When sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should have a status code 200
    And fetch field "(SIGN_UUID)(jq).ocs.data.data[0].signers[]|select(.me).sign_request_uuid" from previous JSON response
    When sending "post" to ocs "/apps/libresign/api/v1/sign/uuid/<SIGN_UUID>"
      | method | clickToSign |
    Then the response should have a status code 200

  Scenario: A finished document accepts new observers but releases no new signer
    Given user "seq-frank" exists
    And user "seq-gina" exists
    And user "seq-hugo" exists
    And reset notifications of user "seq-frank"
    And reset notifications of user "seq-gina"
    And reset notifications of user "seq-hugo"
    And as user "admin"
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/signature_flow"
      | value | ordered_numeric |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/enable_observer_profile"
      | value | true |
    And the response should have a status code 200
    When sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"seq-frank"}],"signingOrder":1}] |
      | name | Finished request |
    Then the response should have a status code 200
    And fetch field "(FILE_UUID)ocs.data.uuid" from previous JSON response
    Given as user "seq-frank"
    When sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should have a status code 200
    And fetch field "(SIGN_UUID)(jq).ocs.data.data[0].signers[]|select(.me).sign_request_uuid" from previous JSON response
    When sending "post" to ocs "/apps/libresign/api/v1/sign/uuid/<SIGN_UUID>"
      | method | clickToSign |
    Then the response should have a status code 200
    Given as user "admin"
    When sending "patch" to ocs "/apps/libresign/api/v1/request-signature"
      | uuid | <FILE_UUID> |
      | status | 1 |
      | signers | [{"identifyMethods":[{"method":"account","value":"seq-frank"}],"signingOrder":1},{"identifyMethods":[{"method":"account","value":"seq-gina"}],"signingOrder":2},{"identifyMethods":[{"method":"account","value":"seq-hugo"}],"participantRole":"observer"}] |
    Then the response should have a status code 200
    Given as user "seq-gina"
    When sending "get" to ocs "/apps/notifications/api/v2/notifications"
    Then the response should be a JSON array with the following mandatory values
      | key                   | value |
      | (jq).ocs.data\|length | 0     |
    Given as user "seq-gina"
    When sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should be a JSON array with the following mandatory values
      | key                        | value |
      | (jq).ocs.data.data\|length | 0     |
    Given as user "seq-hugo"
    When sending "get" to ocs "/apps/notifications/api/v2/notifications"
    Then the response should be a JSON array with the following mandatory values
      | key                   | value |
      | (jq).ocs.data\|length | 1     |
    Given as user "seq-hugo"
    When sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should be a JSON array with the following mandatory values
      | key                        | value |
      | (jq).ocs.data.data\|length | 1     |

  Scenario: A signer sent back to wait is notified again when the turn comes back
    Given user "seq-ivy" exists
    And user "seq-jack" exists
    And user "seq-kate" exists
    And user "seq-leo" exists
    And reset notifications of user "seq-ivy"
    And reset notifications of user "seq-jack"
    And reset notifications of user "seq-kate"
    And reset notifications of user "seq-leo"
    And as user "admin"
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/signature_flow"
      | value | ordered_numeric |
    And the response should have a status code 200
    When sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"seq-ivy"}],"signingOrder":1},{"identifyMethods":[{"method":"account","value":"seq-jack"}],"signingOrder":2},{"identifyMethods":[{"method":"account","value":"seq-kate"}],"signingOrder":3}] |
      | name | Turn comes back |
    Then the response should have a status code 200
    And fetch field "(FILE_UUID)ocs.data.uuid" from previous JSON response
    And fetch field "(FILE_ID)ocs.data.id" from previous JSON response
    Given as user "seq-ivy"
    When sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should have a status code 200
    And fetch field "(SIGN_UUID)(jq).ocs.data.data[0].signers[]|select(.me).sign_request_uuid" from previous JSON response
    When sending "post" to ocs "/apps/libresign/api/v1/sign/uuid/<SIGN_UUID>"
      | method | clickToSign |
    Then the response should have a status code 200
    Given as user "seq-jack"
    When sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should have a status code 200
    And fetch field "(SIGN_UUID)(jq).ocs.data.data[0].signers[]|select(.me).sign_request_uuid" from previous JSON response
    When sending "post" to ocs "/apps/libresign/api/v1/sign/uuid/<SIGN_UUID>"
      | method | clickToSign |
    Then the response should have a status code 200
    Given as user "seq-kate"
    When sending "get" to ocs "/apps/notifications/api/v2/notifications"
    Then the response should be a JSON array with the following mandatory values
      | key                   | value |
      | (jq).ocs.data\|length | 1     |
    And reset notifications of user "seq-kate"
    Given as user "admin"
    When sending "patch" to ocs "/apps/libresign/api/v1/request-signature"
      | uuid | <FILE_UUID> |
      | status | 1 |
      | signers | [{"identifyMethods":[{"method":"account","value":"seq-ivy"}],"signingOrder":1},{"identifyMethods":[{"method":"account","value":"seq-jack"}],"signingOrder":2},{"identifyMethods":[{"method":"account","value":"seq-kate"}],"signingOrder":3},{"identifyMethods":[{"method":"account","value":"seq-leo"}],"signingOrder":1}] |
    Then the response should have a status code 200
    Given as user "seq-kate"
    When sending "get" to ocs "/apps/notifications/api/v2/notifications"
    Then the response should be a JSON array with the following mandatory values
      | key                   | value |
      | (jq).ocs.data\|length | 0     |
    Given as user "seq-leo"
    When sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should have a status code 200
    And fetch field "(SIGN_UUID)(jq).ocs.data.data[0].signers[]|select(.me).sign_request_uuid" from previous JSON response
    When sending "post" to ocs "/apps/libresign/api/v1/sign/uuid/<SIGN_UUID>"
      | method | clickToSign |
    Then the response should have a status code 200
    Given as user "seq-kate"
    When sending "get" to ocs "/apps/notifications/api/v2/notifications"
    Then the response should be a JSON array with the following mandatory values
      | key                   | value |
      | (jq).ocs.data\|length | 1     |
    Given as user "seq-kate"
    When sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should have a status code 200
    And fetch field "(SIGN_UUID)(jq).ocs.data.data[0].signers[]|select(.me).sign_request_uuid" from previous JSON response
    When sending "post" to ocs "/apps/libresign/api/v1/sign/uuid/<SIGN_UUID>"
      | method | clickToSign |
    Then the response should have a status code 200

  Scenario: Removing the order-zero signer releases the next order
    Given user "seq-mia" exists
    And user "seq-noah" exists
    And reset notifications of user "seq-mia"
    And reset notifications of user "seq-noah"
    And as user "admin"
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/signature_flow"
      | value | ordered_numeric |
    And the response should have a status code 200
    When sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"seq-mia"}],"signingOrder":0},{"identifyMethods":[{"method":"account","value":"seq-noah"}],"signingOrder":1}] |
      | name | Order zero removed |
    Then the response should have a status code 200
    And fetch field "(FILE_UUID)ocs.data.uuid" from previous JSON response
    And fetch field "(FILE_ID)ocs.data.id" from previous JSON response
    Given as user "seq-noah"
    When sending "get" to ocs "/apps/notifications/api/v2/notifications"
    Then the response should be a JSON array with the following mandatory values
      | key                   | value |
      | (jq).ocs.data\|length | 0     |
    Given as user "admin"
    When sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should have a status code 200
    And fetch field "(REMOVE_SIGNER_ID)(jq).ocs.data.data[0].signers[]|select(.signingOrder==0).signRequestId" from previous JSON response
    When sending "delete" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/<REMOVE_SIGNER_ID>"
    Then the response should have a status code 200
    Given as user "seq-noah"
    When sending "get" to ocs "/apps/notifications/api/v2/notifications"
    Then the response should be a JSON array with the following mandatory values
      | key                   | value |
      | (jq).ocs.data\|length | 1     |
    Given as user "seq-noah"
    When sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should have a status code 200
    And fetch field "(SIGN_UUID)(jq).ocs.data.data[0].signers[]|select(.me).sign_request_uuid" from previous JSON response
    When sending "post" to ocs "/apps/libresign/api/v1/sign/uuid/<SIGN_UUID>"
      | method | clickToSign |
    Then the response should have a status code 200

  Scenario: Replacing the first signer invites only the signer whose turn it is, once
    Given user "seq-olga" exists
    And user "seq-pete" exists
    And user "seq-quinn" exists
    And reset notifications of user "seq-olga"
    And reset notifications of user "seq-pete"
    And reset notifications of user "seq-quinn"
    And as user "admin"
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/signature_flow"
      | value | ordered_numeric |
    And the response should have a status code 200
    When sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"seq-olga"}],"signingOrder":1},{"identifyMethods":[{"method":"account","value":"seq-pete"}],"signingOrder":2}] |
      | name | First signer replaced |
    Then the response should have a status code 200
    And fetch field "(FILE_UUID)ocs.data.uuid" from previous JSON response
    Given as user "admin"
    When sending "patch" to ocs "/apps/libresign/api/v1/request-signature"
      | uuid | <FILE_UUID> |
      | status | 1 |
      | signers | [{"identifyMethods":[{"method":"account","value":"seq-pete"}],"signingOrder":2},{"identifyMethods":[{"method":"account","value":"seq-quinn"}],"signingOrder":1}] |
    Then the response should have a status code 200
    Given as user "seq-pete"
    When sending "get" to ocs "/apps/notifications/api/v2/notifications"
    Then the response should be a JSON array with the following mandatory values
      | key                   | value |
      | (jq).ocs.data\|length | 0     |
    Given as user "seq-quinn"
    When sending "get" to ocs "/apps/notifications/api/v2/notifications"
    Then the response should be a JSON array with the following mandatory values
      | key                   | value |
      | (jq).ocs.data\|length | 1     |
    Given as user "admin"
    When sending "patch" to ocs "/apps/libresign/api/v1/request-signature"
      | uuid | <FILE_UUID> |
      | status | 1 |
      | signers | [{"identifyMethods":[{"method":"account","value":"seq-pete"}],"signingOrder":2}] |
    Then the response should have a status code 200
    Given as user "seq-pete"
    When sending "get" to ocs "/apps/notifications/api/v2/notifications"
    Then the response should be a JSON array with the following mandatory values
      | key                   | value |
      | (jq).ocs.data\|length | 1     |
