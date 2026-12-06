package api

import "reflect"

// The project import models (docs/25, D134), checked like the others in
// openapi_test.go.
func init() {
	for typ, schema := range map[reflect.Type]string{
		reflect.TypeFor[ImportPlatform]():              "ImportSourceOptionData",
		reflect.TypeFor[ImportSource]():                "ImportSourceData",
		reflect.TypeFor[MissingScope]():                "MissingScope",
		reflect.TypeFor[ImportDiscovery]():             "ImportDiscoveryData",
		reflect.TypeFor[ImportProgress]():              "ImportRunProgressData",
		reflect.TypeFor[ImportItem]():                  "ImportRunItemData",
		reflect.TypeFor[ImportRunProject]():            "ImportRunProjectData",
		reflect.TypeFor[ImportServer]():                "ImportServerData",
		reflect.TypeFor[ImportRepository]():            "ImportRepositoryData",
		reflect.TypeFor[NeedsYouAnswer]():              "NeedsYouAnswer",
		reflect.TypeFor[NeedsYouQuestion]():            "NeedsYouQuestion",
		reflect.TypeFor[ImportDoneRow]():               "ImportDoneRowData",
		reflect.TypeFor[ImportDone]():                  "ImportDoneData",
		reflect.TypeFor[ProjectImport]():               "ImportRunResource",
		reflect.TypeFor[ProjectImportSummary]():        "ImportRunSummaryData",
		reflect.TypeFor[ImportInventoryService]():      "ImportInventoryServiceData",
		reflect.TypeFor[ImportInventoryDatabase]():     "ImportInventoryDatabaseData",
		reflect.TypeFor[ImportInventoryEnvironment]():  "ImportInventoryEnvironmentData",
		reflect.TypeFor[ImportInventoryProject]():      "ImportInventoryProjectData",
		reflect.TypeFor[ImportInventory]():             "ImportInventoryResource",
		reflect.TypeFor[ImportPlanStats]():             "ImportPlanStatsData",
		reflect.TypeFor[ImportChoices]():               "ImportChoices",
		reflect.TypeFor[ImportPlanService]():           "ImportPlanServiceData",
		reflect.TypeFor[ImportPlanProject]():           "ImportPlanProjectData",
		reflect.TypeFor[ImportPlanEnvironment]():       "ImportPlanEnvironmentData",
		reflect.TypeFor[PlannedService]():              "PlannedService",
		reflect.TypeFor[ImportPlanDataItem]():          "ImportPlanDataItemData",
		reflect.TypeFor[PlannedDomain]():               "PlannedDomainItem",
		reflect.TypeFor[ImportPlan]():                  "ImportPlanResource",
		reflect.TypeFor[ConnectImportSourceRequest]():  "ConnectImportSourceData",
		reflect.TypeFor[SaveImportChoicesRequest]():    "SaveImportChoicesData",
		reflect.TypeFor[AnswerImportQuestionRequest](): "AnswerImportQuestionData",
		reflect.TypeFor[SkipImportItemRequest]():       "SkipImportItemData",
	} {
		models[typ] = schema
	}
}
