Feature: file-list
  Scenario: Return a list with two signers
    Given as user "admin"
    Given user "signer1" exists
    Given user "signer2" exists
    And set the email of user "signer1" to "signer1@domain.test"
    And set the email of user "signer2" to ""
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | signers | [{"identifyMethods":[{"method":"email","value":"signer1@domain.test"}]},{"identifyMethods":[{"method":"account","value":"signer2"}]}] |
      | name | document |
    And the response should have a status code 200
    When sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should be a JSON array with the following mandatory values
      | key                                                        | value                   |
      | (jq).ocs.data.data[0].name                                 | document                |
      | (jq).ocs.data.data[0].status                               | 1                       |
      | (jq).ocs.data.data[0].statusText                           | Ready to sign           |
      | (jq).ocs.data.data[0].requested_by.userId                  | admin                   |
      | (jq).ocs.data.data[0].signers\|length                      | 2                       |
      | (jq).ocs.data.data[0].signers[0].email                     | signer1@domain.test     |
      | (jq).ocs.data.data[0].signers[0].identifyMethods\|length   | 1                       |
      | (jq).ocs.data.data[0].signers[0].identifyMethods[0].method | email                   |
      | (jq).ocs.data.data[0].signers[0].me                        | false                   |
      | (jq).ocs.data.data[0].signers[1].email                     |                         |
      | (jq).ocs.data.data[0].signers[1].me                        | false                   |
      | (jq).ocs.data.data[0].signers[0].identifyMethods\|length   | 1                       |
      | (jq).ocs.data.data[0].signers[1].identifyMethods[0].method | account                 |
      | (jq).ocs.data.data\|length                                 | 1                       |
      | (jq).ocs.data.pagination.total                             | 1                       |
    When fetch field "(FILE_ID)ocs.data.data.0.id" from previous JSON response
    And fetch field "(SIGN_REQUEST_ID)ocs.data.data.0.signers.0.signRequestId" from previous JSON response
    And sending "delete" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/<SIGN_REQUEST_ID>"
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should be a JSON array with the following mandatory values
      | key                                                        | value                   |
      | (jq).ocs.data.data[0].name                                 | document                |
      | (jq).ocs.data.data[0].status                               | 1                       |
      | (jq).ocs.data.data[0].statusText                           | Ready to sign           |
      | (jq).ocs.data.data[0].requested_by.userId                  | admin                   |
      | (jq).ocs.data.data[0].signers\|length                      | 1                       |
      | (jq).ocs.data.data[0].signers[0].email                     |                         |
      | (jq).ocs.data.data[0].signers[0].me                        | false                   |
      | (jq).ocs.data.data[0].signers[0].identifyMethods\|length   | 1                       |
      | (jq).ocs.data.data[0].signers[0].identifyMethods[0].method | account                 |

  Scenario: Return a list with 3 pages
    Given as user "admin"
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/identify_methods"
      | value | (string){"can_create_account":false,"factors":[{"name":"email","enabled":true,"requirement":"required"}]} |
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | signers | [{"identifyMethods":[{"method":"email","value":"signer1@domain.test"}]}] |
      | name | document |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | signers | [{"identifyMethods":[{"method":"email","value":"signer1@domain.test"}]}] |
      | name | document |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | signers | [{"identifyMethods":[{"method":"email","value":"signer1@domain.test"}]}] |
      | name | document |
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | signers | [{"identifyMethods":[{"method":"email","value":"signer1@domain.test"}]}] |
      | name | document |
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | signers | [{"identifyMethods":[{"method":"email","value":"signer1@domain.test"}]}] |
      | name | document |
    And the response should have a status code 200
    # first page
    When sending "get" to ocs "/apps/libresign/api/v1/file/list?length=2"
    Then the response should be a JSON array with the following mandatory values
      | key                              | value                      |
      | (jq).ocs.data.data[0].name       | document                   |
      | (jq).ocs.data.pagination.total   | 5                          |
      | (jq).ocs.data.pagination.current | <BASE_URL>/ocsapp/apps/libresign/api/v1/file/list?length=2&page=1 |
      | (jq).ocs.data.pagination.next    | <BASE_URL>/ocsapp/apps/libresign/api/v1/file/list?length=2&page=2 |
      | (jq).ocs.data.pagination.prev    | null                       |
      | (jq).ocs.data.pagination.last    | <BASE_URL>/ocsapp/apps/libresign/api/v1/file/list?length=2&page=3 |
      | (jq).ocs.data.pagination.first   | null                       |
    # second page
    When sending "get" to ocs "/apps/libresign/api/v1/file/list?length=2&page=2"
    Then the response should be a JSON array with the following mandatory values
      | key                              | value                      |
      | (jq).ocs.data.data[0].name       | document                   |
      | (jq).ocs.data.pagination.total   | 5                          |
      | (jq).ocs.data.pagination.current | <BASE_URL>/ocsapp/apps/libresign/api/v1/file/list?length=2&page=2 |
      | (jq).ocs.data.pagination.next    | <BASE_URL>/ocsapp/apps/libresign/api/v1/file/list?length=2&page=3 |
      | (jq).ocs.data.pagination.prev    | <BASE_URL>/ocsapp/apps/libresign/api/v1/file/list?length=2&page=1 |
      | (jq).ocs.data.pagination.last    | <BASE_URL>/ocsapp/apps/libresign/api/v1/file/list?length=2&page=3 |
      | (jq).ocs.data.pagination.first   | <BASE_URL>/ocsapp/apps/libresign/api/v1/file/list?length=2&page=1 |
    # last page
    When sending "get" to ocs "/apps/libresign/api/v1/file/list?page=3&length=2"
    Then the response should be a JSON array with the following mandatory values
      | key                              | value                      |
      | (jq).ocs.data.data[0].name       | document                   |
      | (jq).ocs.data.pagination.total   | 5                          |
      | (jq).ocs.data.pagination.current | <BASE_URL>/ocsapp/apps/libresign/api/v1/file/list?length=2&page=3 |
      | (jq).ocs.data.pagination.next    | null                       |
      | (jq).ocs.data.pagination.prev    | <BASE_URL>/ocsapp/apps/libresign/api/v1/file/list?length=2&page=2 |
      | (jq).ocs.data.pagination.last    | null                       |
      | (jq).ocs.data.pagination.first   | <BASE_URL>/ocsapp/apps/libresign/api/v1/file/list?length=2&page=1 |
