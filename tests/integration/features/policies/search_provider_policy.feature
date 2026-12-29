Feature: policies/search_provider_policy
  @api
  Scenario: The policy controls the unified search without changing the internal file list
    Given as user "admin"
    And user "signer1" exists
    And sending "delete" to ocs "/apps/libresign/api/v1/policies/user/signer1/search_provider_enabled"
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/search_provider_enabled"
      """
      {"value": null}
      """
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file    | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]}] |
      | name    | Searchable contract |
    And the response should have a status code 200

    # Enabled by default
    Given as user "signer1"
    When sending "get" to ocs "/search/providers"
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                                                             | value |
      | (jq)[.ocs.data[] \| select(.id == "libresign_files")] \| length | 1     |
    When sending "get" to ocs "/search/providers/libresign_files/search?term=Searchable"
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                             | value               |
      | (jq).ocs.data.entries \| length | 1                   |
      | (jq).ocs.data.entries[0].title  | Searchable contract |

    # Disabled by the system rule: hidden, and a direct request finds nothing
    Given as user "admin"
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/search_provider_enabled"
      | value              | false |
      | allowChildOverride | true  |
    And the response should have a status code 200
    And as user "signer1"
    When sending "get" to ocs "/search/providers"
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                                                             | value |
      | (jq)[.ocs.data[] \| select(.id == "libresign_files")] \| length | 0     |
    When sending "get" to ocs "/search/providers/libresign_files/search?term=Searchable"
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                             | value |
      | (jq).ocs.data.entries \| length | 0     |
      | (jq).ocs.data.isPaginated       | false |
    When sending "get" to ocs "/apps/libresign/api/v1/file/list"
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                         | value               |
      | (jq).ocs.data.data \| length | 1                   |
      | (jq).ocs.data.data[0].name  | Searchable contract |

    # A rule for the account overrides the system rule
    Given as user "admin"
    And sending "put" to ocs "/apps/libresign/api/v1/policies/user/signer1/search_provider_enabled"
      | value | true |
    And the response should have a status code 200
    And as user "signer1"
    When sending "get" to ocs "/search/providers/libresign_files/search?term=Searchable"
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                             | value |
      | (jq).ocs.data.entries \| length | 1     |

    # The account cannot choose for itself
    When sending "put" to ocs "/apps/libresign/api/v1/policies/user/search_provider_enabled"
      | value | false |
    Then the response should have a status code 400

    Given as user "admin"
    And sending "delete" to ocs "/apps/libresign/api/v1/policies/user/signer1/search_provider_enabled"
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/search_provider_enabled"
      """
      {"value": null}
      """
    And the response should have a status code 200
