Feature: Automatic reminders
  In order to not bother people with documents they cannot sign
  As a document owner
  I want automatic reminders to reach only who can sign now

  @external
  Scenario: Only who can still sign receives the automatic reminder
    Given as user "admin"
    And user "signer1" exists
    And set the email of user "signer1" to "rejected@domain.test"
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And run the command "config:app:set activity notify_email_libresign_file_to_sign --value=1" with result code 0
    And activity preference "notify_email_libresign_file_to_sign" for user "signer1" is set to "1"
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/identify_methods"
      | value | (string){"can_create_account":false,"factors":[{"name":"account","enabled":true,"requirement":"optional","signatureMethods":{"clickToSign":{"enabled":true}}},{"name":"email","enabled":true,"requirement":"optional","signatureMethods":{"clickToSign":{"enabled":true}}}]} |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/enable_observer_profile"
      | value | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_enabled"
      | value | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_behavior"
      | value | continue |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/reminder_settings"
      | value | (string){"days_before":1,"days_between":1,"max":5,"send_timer":"10:00"} |
    And the response should have a status code 200
    And my inbox is empty
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | name | Document with automatic reminder |
      | signers | [{"displayName":"Can sign","identifyMethods":[{"method":"email","value":"can-sign@domain.test"}]},{"displayName":"Rejected","identifyMethods":[{"method":"account","value":"signer1"}]},{"displayName":"Observer","participantRole":"observer","identifyMethods":[{"method":"email","value":"observer@domain.test"}]}] |
    And the response should have a status code 200
    And fetch field "(FILE_ID)ocs.data.id" from previous JSON response
    And there should be 3 emails in my inbox
    And as user "signer1"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
    And the response should have a status code 200
    And the signature request notifications were sent 2 days ago
    And my inbox is empty
    When the automatic reminders are sent
    Then there should be 1 emails in my inbox
    And I open the latest email to "can-sign@domain.test"
