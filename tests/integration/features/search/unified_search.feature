Feature: unified search
  @api
  Scenario: Only the owner sees where the file is stored
    Given as user "admin"
    And user "signer1" exists
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/identify_methods"
      | value | (string){"factors":[{"name":"account","enabled":true,"requirement":"required"}]} |
    And the response should have a status code 200
    And user "admin" sends WebDAV "MKCOL" to "Clients"
    And user "admin" uploads file "tests/php/fixtures/pdfs/small_valid.pdf" to "Clients/contract.pdf"
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file    | {"path":"/Clients/contract.pdf"}                               |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]}] |
      | name    | search-owner-folder                                            |
    And the response should have a status code 200
    When sending "get" to ocs "/search/providers/libresign_files/search?term=search-owner-folder"
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                                                     | value                 |
      | (jq).ocs.data.entries \| length                         | 1                     |
      | (jq).ocs.data.entries[0].attributes.path                | /Clients/contract.pdf |
      | (jq).ocs.data.entries[0].subline \| contains("Clients") | true                  |
    When as user "signer1"
    And sending "get" to ocs "/search/providers/libresign_files/search?term=search-owner-folder"
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                                              | value |
      | (jq).ocs.data.entries \| length                  | 1     |
      | (jq).ocs.data.entries[0].attributes \| length    | 0     |
      | (jq).ocs.data \| tostring \| contains("Clients") | false |
