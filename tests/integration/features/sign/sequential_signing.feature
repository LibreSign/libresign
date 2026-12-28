Feature: sequential-signing
  Background:
    Given as user "admin"
    And run the command "config:app:set libresign signing_mode --value=sync --type=string" with result code 0
    And run the command "libresign:install --use-local-cert --java" with result code 0
    And run the command "libresign:install --use-local-cert --jsignpdf" with result code 0
    And run the command "libresign:install --use-local-cert --pdftk" with result code 0
    And run the command "libresign:configure:openssl --cn=Common\ Name" with result code 0
    And sending "post" to ocs "/apps/provisioning_api/api/v1/config/apps/libresign/identify_methods"
      | value | (string)[{"name":"account","enabled":true,"mandatory":true,"signatureMethods":{"clickToSign":{"enabled":true}}}] |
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
    And sending "post" to ocs "/apps/libresign/api/v1/admin/signature-flow/config"
      | enabled | true            |
      | mode    | ordered_numeric |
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

  @api
  Scenario: Signers of an envelope created in one request sign in the requested order
    Given user "signer1" exists
    And user "signer2" exists
    And sending "post" to ocs "/apps/libresign/api/v1/admin/signature-flow/config"
      | enabled | true            |
      | mode    | ordered_numeric |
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
  Scenario: The signing order chosen by the requester also applies to the documents of an envelope
    Given user "signer1" exists
    And user "signer2" exists
    When sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | files | [{"base64":"<SMALL_VALID_PDF_BASE64>","name":"Doc1.pdf"},{"base64":"<SMALL_VALID_PDF_BASE64>","name":"Doc2.pdf"}] |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}],"signingOrder":1},{"identifyMethods":[{"method":"account","value":"signer2"}],"signingOrder":2}] |
      | name | Ordered package |
      | status | 1 |
      | signatureFlow | ordered_numeric |
    Then the response should have a status code 200
    And fetch field "(DOCUMENT_UUID)ocs.data.files.0.uuid" from previous JSON response
    When sending "get" to ocs "/apps/libresign/api/v1/file/validate/uuid/<DOCUMENT_UUID>"
    Then the response should have a status code 200
    # The first signer can sign the document and the second one waits
    And the response should be a JSON array with the following mandatory values
      | key                                       | value |
      | (jq)[.ocs.data.signers[].status]\|tojson | [1,0] |
