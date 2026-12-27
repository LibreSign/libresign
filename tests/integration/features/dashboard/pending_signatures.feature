Feature: dashboard/pending_signatures
  Background:
    Given as user "admin"
    And run the command "libresign:install --use-local-cert --java" with result code 0
    And run the command "libresign:install --use-local-cert --jsignpdf" with result code 0
    And run the command "libresign:install --use-local-cert --pdftk" with result code 0
    And run the command "libresign:configure:openssl --cn=Common\ Name" with result code 0
    And sending "post" to ocs "/apps/provisioning_api/api/v1/config/apps/libresign/identify_methods"
      | value | (string)[{"name":"account","enabled":true,"mandatory":true,"signatureMethods":{"clickToSign":{"enabled":true}}}] |
    And the response should have a status code 200
    And user "signer1" exists
    And set the email of user "signer1" to "pending@domain.test"
    And user "signer2" exists

  Scenario: Each account sees only what it can sign now
    Given sending "post" to ocs "/apps/libresign/api/v1/admin/signature-flow/config"
      | enabled | true            |
      | mode    | ordered_numeric |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}],"signingOrder":1},{"identifyMethods":[{"method":"account","value":"signer2"}],"signingOrder":2}] |
      | name | Contract |
    And the response should have a status code 200
    # Who only requested the signatures has nothing to sign
    When sending "get" to ocs "/apps/dashboard/api/v2/widget-items?widgets[]=libresign_pending_signatures"
    Then the response should be a JSON array with the following mandatory values
      | key                                                      | value |
      | (jq).ocs.data.libresign_pending_signatures.items\|length | 0     |
    # The second signer waits for the first one
    Given as user "signer2"
    When sending "get" to ocs "/apps/dashboard/api/v2/widget-items?widgets[]=libresign_pending_signatures"
    Then the response should be a JSON array with the following mandatory values
      | key                                                      | value |
      | (jq).ocs.data.libresign_pending_signatures.items\|length | 0     |
    Given as user "signer1"
    When sending "get" to ocs "/apps/dashboard/api/v2/widget-items?widgets[]=libresign_pending_signatures"
    Then the response should be a JSON array with the following mandatory values
      | key                                                       | value    |
      | (jq).ocs.data.libresign_pending_signatures.items\|length  | 1        |
      | (jq).ocs.data.libresign_pending_signatures.items[0].title | Contract |
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(SIGN_REQUEST_UUID)ocs.data.data.0.signers.0.sign_request_uuid" from previous JSON response
    # After the first signature the turn passes to the second signer
    When sending "post" to ocs "/apps/libresign/api/v1/sign/uuid/<SIGN_REQUEST_UUID>"
      | method | clickToSign |
    Then the response should have a status code 200
    When sending "get" to ocs "/apps/dashboard/api/v2/widget-items?widgets[]=libresign_pending_signatures"
    Then the response should be a JSON array with the following mandatory values
      | key                                                      | value |
      | (jq).ocs.data.libresign_pending_signatures.items\|length | 0     |
    Given as user "signer2"
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(SIGN_REQUEST_UUID)ocs.data.data.0.signers.1.sign_request_uuid" from previous JSON response
    When sending "get" to ocs "/apps/dashboard/api/v2/widget-items?widgets[]=libresign_pending_signatures"
    Then the response should be a JSON array with the following mandatory values
      | key                                                                                       | value |
      | (jq).ocs.data.libresign_pending_signatures.items\|length                                  | 1     |
      | (jq).ocs.data.libresign_pending_signatures.items[0].link\|contains("<SIGN_REQUEST_UUID>") | true  |

  Scenario: A request made to an account by its email is listed
    Given sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | signers | [{"displayName":"Signer 1","identifyMethods":[{"method":"account","value":"pending@domain.test"}]}] |
      | name | Contract |
    And the response should have a status code 200
    And as user "signer1"
    When sending "get" to ocs "/apps/dashboard/api/v2/widget-items?widgets[]=libresign_pending_signatures"
    Then the response should be a JSON array with the following mandatory values
      | key                                                       | value    |
      | (jq).ocs.data.libresign_pending_signatures.items\|length  | 1        |
      | (jq).ocs.data.libresign_pending_signatures.items[0].title | Contract |
