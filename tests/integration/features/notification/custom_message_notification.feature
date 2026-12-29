Feature: Custom message for signers
  In order to provide personalized instructions to signers
  As a document owner
  I want to send custom messages to signers via email

  Background:
    Given as user "admin"
    And user "signer1" exists
    And set the email of user "signer1" to "signer1@test.com"
    And my inbox is empty
    And reset notifications of user "signer1"
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And run the command "config:app:set activity notify_email_libresign_file_to_sign --value=1" with result code 0
    And activity preference "notify_email_libresign_file_to_sign" for user "signer1" is set to "1"

  Scenario: Account method - default message without custom description
    When sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | name | Document without custom message |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]}] |
    Then the response should have a status code 200
    And there should be 1 emails in my inbox
    When I open the latest email to "signer1@test.com" with subject "LibreSign: A document is ready for your signature"
    Then I should see "A document is ready for your signature" in the opened email

  Scenario: Account method - custom description in email
    When sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | name | Document with custom message |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}],"description":"Please review section 3 and the appendix before signing."}] |
    Then the response should have a status code 200
    And there should be 1 emails in my inbox
    When I open the latest email to "signer1@test.com" with subject "LibreSign: A document is ready for your signature"
    Then I should see "Please review section 3 and the appendix before signing" in the opened email
    And I should see "A document is ready for your signature" in the opened email

  Scenario: Email method - default notification
    When sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | name | Document for email method |
      | signers | [{"identifyMethods":[{"method":"email","value":"external@domain.test"}],"displayName":"External Signer"}] |
    Then the response should have a status code 200

  Scenario: Email method - custom description via reminder
    Given sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | name | Document for email with description |
      | signers | [{"identifyMethods":[{"method":"email","value":"external@domain.test"}],"displayName":"External Signer","description":"Urgent: Please sign by end of day."}] |
    And the response should have a status code 200
    And fetch field "(FILE_ID)ocs.data.id" from previous JSON response
    And fetch field "(SIGN_REQUEST_ID)ocs.data.signers.0.signRequestId" from previous JSON response
    And my inbox is empty
    When sending "post" to ocs "/apps/libresign/api/v1/notify/signer"
      | fileId | <FILE_ID> |
      | signRequestId | <SIGN_REQUEST_ID> |
    Then the response should have a status code 200
    And there should be 1 emails in my inbox
    When I open the latest email to "external@domain.test"
    Then I should see "Urgent: Please sign by end of day" in the opened email

  Scenario: Bulk reminder to an account selected by uid
    Given sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | name | Document for bulk reminder |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]}] |
    And the response should have a status code 200
    And fetch field "(FILE_ID)ocs.data.id" from previous JSON response
    And my inbox is empty
    When sending "post" to ocs "/apps/libresign/api/v1/notify/signers"
      | fileId | <FILE_ID> |
      | signers | [{"uid":"signer1"}] |
    Then the response should have a status code 200
    And there should be 1 emails in my inbox

  Scenario: Bulk reminder to a signer selected by sign request ID
    Given sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | name | Document for bulk reminder |
      | signers | [{"identifyMethods":[{"method":"email","value":"external@domain.test"}],"displayName":"External Signer"},{"identifyMethods":[{"method":"account","value":"signer1"}]}] |
    And the response should have a status code 200
    And fetch field "(FILE_ID)ocs.data.id" from previous JSON response
    And fetch field "(SIGN_REQUEST_ID)ocs.data.signers.0.signRequestId" from previous JSON response
    And my inbox is empty
    When sending "post" to ocs "/apps/libresign/api/v1/notify/signers"
      | fileId | <FILE_ID> |
      | signers | [{"signRequestId":<SIGN_REQUEST_ID>}] |
    Then the response should have a status code 200
    And there should be 1 emails in my inbox
    When I open the latest email to "external@domain.test"

  Scenario: Bulk reminder is refused when one sign request ID belongs to another document
    Given sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | name | Another document |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]}] |
    And the response should have a status code 200
    And fetch field "(OTHER_SIGN_REQUEST_ID)ocs.data.signers.0.signRequestId" from previous JSON response
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | name | Document for bulk reminder |
      | signers | [{"identifyMethods":[{"method":"email","value":"external@domain.test"}],"displayName":"External Signer"}] |
    And the response should have a status code 200
    And fetch field "(FILE_ID)ocs.data.id" from previous JSON response
    And fetch field "(SIGN_REQUEST_ID)ocs.data.signers.0.signRequestId" from previous JSON response
    And my inbox is empty
    When sending "post" to ocs "/apps/libresign/api/v1/notify/signers"
      | fileId | <FILE_ID> |
      | signers | [{"signRequestId":<SIGN_REQUEST_ID>},{"signRequestId":<OTHER_SIGN_REQUEST_ID>}] |
    Then the response should have a status code 422
    And there should be 0 emails in my inbox
