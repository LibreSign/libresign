Feature: move between storages
  A folder shared by another user lives in that user's storage, so moving a file
  into it crosses storages while keeping the file identifier.

  Background:
    Given as user "admin"
    And user "signer1" exists
    And user "signer1" sends WebDAV "MKCOL" to "Team"
    And as user "signer1"
    And sending "post" to ocs "/apps/files_sharing/api/v1/shares"
      | path        | /Team |
      | shareType   | 0     |
      | shareWith   | admin |
      | permissions | 31    |
    And the response should have a status code 200
    And as user "admin"

  Scenario: Moving the original file keeps its signature request
    Given user "admin" uploads file "test.pdf" to "move-me.pdf"
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file    | {"path":"/move-me.pdf"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]}] |
      | name    | move-me |
    And the response should have a status code 200
    When set the custom http header "Destination" with "/remote.php/dav/files/admin/Team/move-me.pdf" as value to next request
    And user "admin" sends WebDAV "MOVE" to "move-me.pdf"
    Then the response should have a status code 201
    When user "admin" gets WebDAV properties for "Team/move-me.pdf"
    Then the WebDAV response should contain property "libresign-signature-status" with value "1"

  Scenario: Moving the signed file keeps the document signed until the file is deleted
    Given run the command "config:app:set libresign signing_mode --value=sync --type=string" with result code 0
    And run the command "libresign:install --use-local-cert --java" with result code 0
    And run the command "libresign:install --use-local-cert --jsignpdf" with result code 0
    And run the command "libresign:install --use-local-cert --pdftk" with result code 0
    And run the command "config:app:set libresign certificate_engine --value=openssl" with result code 0
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/identify_methods"
      | value | (string){"factors":[{"name":"account","enabled":true,"requirement":"required","signatureMethods":{"clickToSign":{"enabled":true}}}]} |
    And user "admin" uploads file "test.pdf" to "contract.pdf"
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file    | {"path":"/contract.pdf"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"admin"}]}] |
      | name    | contract |
    And the response should have a status code 200
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(FILE_ID)ocs.data.data.0.id" from previous JSON response
    And fetch field "(FILE_UUID)ocs.data.data.0.uuid" from previous JSON response
    And fetch field "(SIGN_REQUEST_UUID)ocs.data.data.0.signers.0.sign_request_uuid" from previous JSON response
    And sending "post" to ocs "/apps/libresign/api/v1/sign/uuid/<SIGN_REQUEST_UUID>"
      | method | clickToSign |
    And the response should have a status code 200
    When set the custom http header "Destination" with "/remote.php/dav/files/admin/Team/signed.pdf" as value to next request
    And user "admin" sends WebDAV "MOVE" to "contract.signed_<FILE_ID>.pdf"
    Then the response should have a status code 201
    When sending "get" to ocs "/apps/libresign/api/v1/file/validate/uuid/<FILE_UUID>"
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                                        | value |
      | (jq).ocs.data.status                       | 3     |
      | (jq).ocs.data.signers \| length            | 1     |
      | (jq)(.ocs.data.signers[0].signed != null)  | true  |
    When user "admin" sends WebDAV "DELETE" to "Team/signed.pdf"
    Then the response should have a status code 204
    When user "admin" gets WebDAV properties for "contract.pdf"
    Then the WebDAV response should contain property "libresign-signature-status" with value "0"
