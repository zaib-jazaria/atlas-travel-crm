-- CreateEnum
CREATE TYPE "AtlasPayrollStatus" AS ENUM ('DRAFT', 'APPROVED');

-- CreateEnum
CREATE TYPE "Role" AS ENUM ('OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK', 'VIEWER');

-- CreateEnum
CREATE TYPE "AccountType" AS ENUM ('ASSET', 'LIABILITY', 'EQUITY', 'REVENUE', 'EXPENSE');

-- CreateEnum
CREATE TYPE "JournalStatus" AS ENUM ('DRAFT', 'POSTED', 'REVERSED');

-- CreateEnum
CREATE TYPE "InvoiceStatus" AS ENUM ('DRAFT', 'ISSUED', 'PARTIAL', 'PAID', 'VOID');

-- CreateEnum
CREATE TYPE "EinvoiceStatus" AS ENUM ('NOT_SUBMITTED', 'PENDING', 'SUBMITTED', 'VALID', 'INVALID', 'CANCELLED');

-- CreateEnum
CREATE TYPE "SalesOrderStatus" AS ENUM ('OPEN', 'CLOSED', 'CANCELLED');

-- CreateEnum
CREATE TYPE "PurchaseOrderStatus" AS ENUM ('OPEN', 'CLOSED', 'CANCELLED');

-- CreateEnum
CREATE TYPE "PaymentMethod" AS ENUM ('CASH', 'BANK', 'CHEQUE', 'CARD', 'EFT', 'OTHER');

-- CreateEnum
CREATE TYPE "PaymentStatus" AS ENUM ('DRAFT', 'POSTED', 'VOID');

-- CreateEnum
CREATE TYPE "StockMovementType" AS ENUM ('RECEIVE', 'ISSUE', 'ADJUST', 'TRANSFER');

-- CreateEnum
CREATE TYPE "EinvoiceEnvironment" AS ENUM ('SANDBOX', 'PRODUCTION');

-- CreateEnum
CREATE TYPE "BankReconciliationStatus" AS ENUM ('DRAFT', 'COMPLETED');

-- CreateEnum
CREATE TYPE "CreditNoteStatus" AS ENUM ('DRAFT', 'ISSUED', 'APPLIED', 'VOID');

-- CreateEnum
CREATE TYPE "DebitNoteStatus" AS ENUM ('DRAFT', 'ISSUED', 'APPLIED', 'VOID');

-- CreateEnum
CREATE TYPE "RecurringFrequency" AS ENUM ('WEEKLY', 'MONTHLY', 'QUARTERLY', 'YEARLY');

-- CreateEnum
CREATE TYPE "TravelDepartureStatus" AS ENUM ('PLANNED', 'OPEN', 'FULL', 'CANCELLED', 'COMPLETED');

-- CreateEnum
CREATE TYPE "TravelBookingStatus" AS ENUM ('LEAD', 'QUOTED', 'CONFIRMED', 'CANCELLED');

-- CreateEnum
CREATE TYPE "TravelEnquiryStatus" AS ENUM ('NEW', 'CONTACTED', 'QUOTED', 'WON', 'LOST');

-- CreateEnum
CREATE TYPE "TravelCommissionType" AS ENUM ('PERCENT', 'FIXED');

-- CreateEnum
CREATE TYPE "TravelCommissionUnit" AS ENUM ('PER_TRAVELER', 'PER_BOOKING');

-- CreateEnum
CREATE TYPE "TravelCommissionStatus" AS ENUM ('PENDING', 'APPROVED', 'PAID', 'VOID');

-- CreateEnum
CREATE TYPE "TourCostBasis" AS ENUM ('FIXED', 'PER_PAX');

-- CreateEnum
CREATE TYPE "TourCostComponentType" AS ENUM ('AIR', 'LAND', 'HOTEL', 'TRANSPORT', 'TIPPING', 'VISA', 'INSURANCE', 'MEALS', 'ACTIVITIES', 'OTHER');

-- CreateEnum
CREATE TYPE "TourAllotmentType" AS ENUM ('AIR', 'HOTEL');

-- CreateEnum
CREATE TYPE "TourAllotmentStatus" AS ENUM ('ACTIVE', 'RELEASED', 'FINALIZED', 'CANCELLED');

-- CreateEnum
CREATE TYPE "TravelInvoiceComponentType" AS ENUM ('FLIGHT', 'LAND', 'VISA', 'INSURANCE', 'OTHER');

-- CreateEnum
CREATE TYPE "TravelWhatsappStatus" AS ENUM ('TEST_SENT', 'QUEUED');

-- CreateEnum
CREATE TYPE "TravelWhatsappKind" AS ENUM ('INVOICE', 'PAYMENT', 'DEPOSIT');

-- CreateEnum
CREATE TYPE "TravelConversationStatus" AS ENUM ('OPEN', 'CLOSED');

-- CreateEnum
CREATE TYPE "TravelCommunicationSender" AS ENUM ('CUSTOMER', 'STAFF', 'SYSTEM');

-- CreateEnum
CREATE TYPE "TravelCommunicationStatus" AS ENUM ('RECEIVED', 'QUEUED', 'SENT', 'DELIVERED', 'READ', 'FAILED');

-- CreateTable
CREATE TABLE "AccountBook" (
    "id" TEXT NOT NULL,
    "code" TEXT NOT NULL,
    "name" TEXT NOT NULL,
    "baseCurrency" TEXT NOT NULL DEFAULT 'MYR',
    "fiscalYearStartMonth" INTEGER NOT NULL DEFAULT 1,
    "tin" TEXT,
    "brn" TEXT,
    "industryCode" TEXT,
    "active" BOOLEAN NOT NULL DEFAULT true,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "AccountBook_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "AtlasCompanyMembership" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "userId" TEXT NOT NULL,
    "role" "Role" NOT NULL,
    "active" BOOLEAN NOT NULL DEFAULT true,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT "AtlasCompanyMembership_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "AtlasBranch" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "code" TEXT NOT NULL,
    "name" TEXT NOT NULL,
    "isHeadOffice" BOOLEAN NOT NULL DEFAULT false,
    "active" BOOLEAN NOT NULL DEFAULT true,
    "phone" TEXT,
    "email" TEXT,
    "address" TEXT,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "AtlasBranch_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "AtlasEmployee" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "branchId" TEXT,
    "userId" TEXT,
    "employeeNo" TEXT NOT NULL,
    "fullName" TEXT NOT NULL,
    "employmentStatus" TEXT NOT NULL DEFAULT 'ACTIVE',
    "startDate" DATE,
    "endDate" DATE,
    "department" TEXT,
    "jobTitle" TEXT,
    "managerUserId" TEXT,
    "basicSalary" DECIMAL(18,2),
    "fixedAllowance" DECIMAL(18,2),
    "identityNumber" TEXT,
    "taxNumber" TEXT,
    "epfNumber" TEXT,
    "socsoNumber" TEXT,
    "eisNumber" TEXT,
    "countryCode" TEXT,
    "citizenship" TEXT DEFAULT 'MY',
    "dateOfBirth" DATE,
    "oldIdentityNumber" TEXT,
    "passportNumber" TEXT,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "AtlasEmployee_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "AtlasPayrollRun" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "year" INTEGER NOT NULL,
    "month" INTEGER NOT NULL,
    "status" "AtlasPayrollStatus" NOT NULL DEFAULT 'DRAFT',
    "createdById" TEXT NOT NULL,
    "approvedById" TEXT,
    "approvedAt" TIMESTAMP(3),
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "AtlasPayrollRun_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "AtlasPayrollLine" (
    "id" TEXT NOT NULL,
    "payrollRunId" TEXT NOT NULL,
    "employeeId" TEXT NOT NULL,
    "grossWages" DECIMAL(18,2) NOT NULL,
    "epfEmployee" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "epfEmployer" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "socsoEmployee" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "socsoEmployer" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "eisEmployee" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "eisEmployer" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "pcb" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "cp38" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "skbbkEmployee" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "source" TEXT NOT NULL DEFAULT 'MANUAL_REVIEWED',
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "AtlasPayrollLine_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "AtlasPayrollOpeningBalance" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "employeeId" TEXT NOT NULL,
    "year" INTEGER NOT NULL,
    "salary" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "commission" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "bonus" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "allowance" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "petrol" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "taxExemptAllowance" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "epf" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "socso" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "eis" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "pcb" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "cp38" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "source" TEXT NOT NULL DEFAULT 'TP3_REVIEWED',
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "AtlasPayrollOpeningBalance_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "AtlasStatutoryAnnualReport" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "employeeId" TEXT NOT NULL,
    "year" INTEGER NOT NULL,
    "data" JSONB NOT NULL,
    "reviewedById" TEXT,
    "reviewedAt" TIMESTAMP(3),
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "AtlasStatutoryAnnualReport_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "AtlasStatutoryFiling" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "year" INTEGER NOT NULL,
    "formType" TEXT NOT NULL,
    "status" TEXT NOT NULL DEFAULT 'PREPARING',
    "filedAt" DATE,
    "receiptReference" TEXT,
    "updatedById" TEXT,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "AtlasStatutoryFiling_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "AtlasHrSetting" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "key" TEXT NOT NULL,
    "data" JSONB NOT NULL,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "AtlasHrSetting_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "AtlasHrLeaveRequest" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "employeeId" TEXT NOT NULL,
    "leaveType" TEXT NOT NULL,
    "startDate" DATE NOT NULL,
    "endDate" DATE NOT NULL,
    "reason" TEXT,
    "attachmentName" TEXT,
    "attachmentMime" TEXT,
    "attachmentData" BYTEA,
    "status" TEXT NOT NULL DEFAULT 'PENDING',
    "approvalStep" INTEGER NOT NULL DEFAULT 0,
    "reviewTrail" JSONB,
    "reviewedById" TEXT,
    "reviewedAt" TIMESTAMP(3),
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "AtlasHrLeaveRequest_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "AtlasHrClaim" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "employeeId" TEXT NOT NULL,
    "claimDate" DATE NOT NULL,
    "category" TEXT NOT NULL,
    "description" TEXT NOT NULL,
    "amount" DECIMAL(18,2) NOT NULL,
    "receiptRef" TEXT,
    "attachmentName" TEXT,
    "attachmentMime" TEXT,
    "attachmentData" BYTEA,
    "customValues" JSONB,
    "distanceKm" DECIMAL(18,2),
    "status" TEXT NOT NULL DEFAULT 'PENDING',
    "approvalStep" INTEGER NOT NULL DEFAULT 0,
    "reviewTrail" JSONB,
    "reviewedById" TEXT,
    "reviewedAt" TIMESTAMP(3),
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "AtlasHrClaim_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "AtlasHrAttendance" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "employeeId" TEXT NOT NULL,
    "clockIn" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "clockOut" TIMESTAMP(3),
    "clockOutNote" TEXT,
    "workedMinutes" INTEGER,
    "status" TEXT NOT NULL DEFAULT 'PENDING',
    "shiftStart" TIMESTAMP(3),
    "shiftEnd" TIMESTAMP(3),
    "mode" TEXT NOT NULL DEFAULT 'WORK',
    "note" TEXT,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT "AtlasHrAttendance_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "TravelCompanyProfile" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "name" TEXT NOT NULL,
    "registrationType" TEXT NOT NULL DEFAULT 'BRN',
    "registrationNumber" TEXT,
    "remark" TEXT,
    "msicCode" TEXT,
    "bankAccountNumber" TEXT,
    "businessActivity" TEXT,
    "tin" TEXT,
    "tourismRegistrationNo" TEXT,
    "lhdnEmployerNumber" TEXT,
    "epfEmployerNumber" TEXT,
    "socsoEmployerCode" TEXT,
    "allowTinSearch" BOOLEAN NOT NULL DEFAULT false,
    "sstRegistrationNo" TEXT,
    "sstCommenceDate" DATE,
    "sstCeaseDate" DATE,
    "sstStatus" TEXT,
    "marginSchemeNo" TEXT,
    "verificationStatus" TEXT NOT NULL DEFAULT 'NEW',
    "lastVerifiedDate" DATE,
    "phonePrimary" TEXT,
    "phoneSecondary" TEXT,
    "fax" TEXT,
    "email" TEXT,
    "website" TEXT,
    "mailingAddress1" TEXT,
    "mailingAddress2" TEXT,
    "mailingCity" TEXT,
    "mailingState" TEXT,
    "mailingPostCode" TEXT,
    "mailingCountry" TEXT NOT NULL DEFAULT 'Malaysia',
    "legalAddress1" TEXT,
    "legalAddress2" TEXT,
    "legalCity" TEXT,
    "legalState" TEXT,
    "legalPostCode" TEXT,
    "legalCountry" TEXT,
    "logoData" TEXT,
    "logoMimeType" TEXT,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "TravelCompanyProfile_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "User" (
    "id" TEXT NOT NULL,
    "email" TEXT NOT NULL,
    "passwordHash" TEXT NOT NULL,
    "name" TEXT NOT NULL,
    "staffId" TEXT,
    "whatsappNumber" TEXT,
    "photoData" TEXT,
    "photoMimeType" TEXT,
    "role" "Role" NOT NULL DEFAULT 'CLERK',
    "accountBookId" TEXT,
    "active" BOOLEAN NOT NULL DEFAULT true,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "User_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "Account" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "code" TEXT NOT NULL,
    "name" TEXT NOT NULL,
    "type" "AccountType" NOT NULL,
    "parentId" TEXT,
    "currency" TEXT NOT NULL DEFAULT 'MYR',
    "taxCodeId" TEXT,
    "active" BOOLEAN NOT NULL DEFAULT true,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "Account_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "TaxCode" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "code" TEXT NOT NULL,
    "name" TEXT NOT NULL,
    "rate" DECIMAL(7,4) NOT NULL,
    "taxTypeCode" TEXT DEFAULT '01',
    "description" TEXT,
    "active" BOOLEAN NOT NULL DEFAULT true,

    CONSTRAINT "TaxCode_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "FiscalYear" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "year" INTEGER NOT NULL,
    "startDate" TIMESTAMP(3) NOT NULL,
    "endDate" TIMESTAMP(3) NOT NULL,
    "closed" BOOLEAN NOT NULL DEFAULT false,

    CONSTRAINT "FiscalYear_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "JournalEntry" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "number" TEXT NOT NULL,
    "fiscalYearId" TEXT,
    "date" DATE NOT NULL,
    "description" TEXT NOT NULL,
    "reference" TEXT,
    "status" "JournalStatus" NOT NULL DEFAULT 'POSTED',
    "totalDebit" DECIMAL(18,2) NOT NULL,
    "totalCredit" DECIMAL(18,2) NOT NULL,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "JournalEntry_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "JournalLine" (
    "id" TEXT NOT NULL,
    "journalId" TEXT NOT NULL,
    "accountId" TEXT NOT NULL,
    "description" TEXT,
    "debit" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "credit" DECIMAL(18,2) NOT NULL DEFAULT 0,

    CONSTRAINT "JournalLine_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "Customer" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "code" TEXT NOT NULL,
    "externalReference" TEXT,
    "name" TEXT NOT NULL,
    "email" TEXT,
    "phone" TEXT,
    "taxId" TEXT,
    "brn" TEXT,
    "identificationType" TEXT,
    "identificationNumber" TEXT,
    "addressLine1" TEXT,
    "addressLine2" TEXT,
    "city" TEXT,
    "state" TEXT,
    "postalCode" TEXT,
    "country" TEXT NOT NULL DEFAULT 'MY',
    "currency" TEXT NOT NULL DEFAULT 'MYR',
    "creditLimit" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "outstanding" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "active" BOOLEAN NOT NULL DEFAULT true,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "Customer_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "Supplier" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "code" TEXT NOT NULL,
    "name" TEXT NOT NULL,
    "email" TEXT,
    "phone" TEXT,
    "taxId" TEXT,
    "brn" TEXT,
    "addressLine1" TEXT,
    "addressLine2" TEXT,
    "city" TEXT,
    "state" TEXT,
    "postalCode" TEXT,
    "country" TEXT NOT NULL DEFAULT 'MY',
    "currency" TEXT NOT NULL DEFAULT 'MYR',
    "outstanding" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "active" BOOLEAN NOT NULL DEFAULT true,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "Supplier_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "CustomerInvoice" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "customerId" TEXT NOT NULL,
    "number" TEXT NOT NULL,
    "externalReference" TEXT,
    "date" DATE NOT NULL,
    "dueDate" DATE NOT NULL,
    "currency" TEXT NOT NULL DEFAULT 'MYR',
    "exchangeRate" DECIMAL(18,8) NOT NULL DEFAULT 1,
    "subtotal" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "taxTotal" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "total" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "paid" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "balance" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "status" "InvoiceStatus" NOT NULL DEFAULT 'ISSUED',
    "notes" TEXT,
    "einvoiceStatus" "EinvoiceStatus" NOT NULL DEFAULT 'NOT_SUBMITTED',
    "einvoiceUuid" TEXT,
    "einvoiceLongId" TEXT,
    "einvoiceQR" TEXT,
    "einvoiceValidatedAt" TIMESTAMP(3),
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "CustomerInvoice_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "CustomerInvoiceLine" (
    "id" TEXT NOT NULL,
    "invoiceId" TEXT NOT NULL,
    "itemId" TEXT,
    "description" TEXT NOT NULL,
    "classification" TEXT,
    "quantity" DECIMAL(18,4) NOT NULL,
    "unitPrice" DECIMAL(18,4) NOT NULL,
    "discount" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "taxCodeId" TEXT,
    "taxAmount" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "subtotal" DECIMAL(18,2) NOT NULL,
    "total" DECIMAL(18,2) NOT NULL,
    "lineNo" INTEGER NOT NULL,

    CONSTRAINT "CustomerInvoiceLine_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "SupplierInvoice" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "departureId" TEXT,
    "supplierId" TEXT NOT NULL,
    "number" TEXT NOT NULL,
    "date" DATE NOT NULL,
    "dueDate" DATE NOT NULL,
    "currency" TEXT NOT NULL DEFAULT 'MYR',
    "subtotal" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "taxTotal" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "total" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "paid" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "balance" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "status" "InvoiceStatus" NOT NULL DEFAULT 'ISSUED',
    "notes" TEXT,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "SupplierInvoice_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "SupplierInvoiceLine" (
    "id" TEXT NOT NULL,
    "invoiceId" TEXT NOT NULL,
    "itemId" TEXT,
    "description" TEXT NOT NULL,
    "quantity" DECIMAL(18,4) NOT NULL,
    "unitPrice" DECIMAL(18,4) NOT NULL,
    "discount" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "taxCodeId" TEXT,
    "taxAmount" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "subtotal" DECIMAL(18,2) NOT NULL,
    "total" DECIMAL(18,2) NOT NULL,
    "lineNo" INTEGER NOT NULL,

    CONSTRAINT "SupplierInvoiceLine_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "Item" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "code" TEXT NOT NULL,
    "barcode" TEXT,
    "name" TEXT NOT NULL,
    "description" TEXT,
    "uom" TEXT NOT NULL DEFAULT 'PCS',
    "cost" DECIMAL(18,4) NOT NULL DEFAULT 0,
    "price" DECIMAL(18,4) NOT NULL DEFAULT 0,
    "onHand" DECIMAL(18,4) NOT NULL DEFAULT 0,
    "reorderLevel" DECIMAL(18,4) NOT NULL DEFAULT 0,
    "classification" TEXT,
    "active" BOOLEAN NOT NULL DEFAULT true,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "Item_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "SalesOrder" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "customerId" TEXT NOT NULL,
    "number" TEXT NOT NULL,
    "date" DATE NOT NULL,
    "subtotal" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "taxTotal" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "total" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "status" "SalesOrderStatus" NOT NULL DEFAULT 'OPEN',
    "notes" TEXT,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "SalesOrder_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "SalesOrderLine" (
    "id" TEXT NOT NULL,
    "orderId" TEXT NOT NULL,
    "itemId" TEXT,
    "description" TEXT NOT NULL,
    "quantity" DECIMAL(18,4) NOT NULL,
    "unitPrice" DECIMAL(18,4) NOT NULL,
    "discount" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "taxCodeId" TEXT,
    "taxAmount" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "subtotal" DECIMAL(18,2) NOT NULL,
    "total" DECIMAL(18,2) NOT NULL,
    "lineNo" INTEGER NOT NULL,

    CONSTRAINT "SalesOrderLine_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "PurchaseOrder" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "supplierId" TEXT NOT NULL,
    "number" TEXT NOT NULL,
    "date" DATE NOT NULL,
    "subtotal" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "taxTotal" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "total" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "status" "PurchaseOrderStatus" NOT NULL DEFAULT 'OPEN',
    "notes" TEXT,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "PurchaseOrder_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "PurchaseOrderLine" (
    "id" TEXT NOT NULL,
    "orderId" TEXT NOT NULL,
    "itemId" TEXT,
    "description" TEXT NOT NULL,
    "quantity" DECIMAL(18,4) NOT NULL,
    "unitPrice" DECIMAL(18,4) NOT NULL,
    "discount" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "taxCodeId" TEXT,
    "taxAmount" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "subtotal" DECIMAL(18,2) NOT NULL,
    "total" DECIMAL(18,2) NOT NULL,
    "lineNo" INTEGER NOT NULL,

    CONSTRAINT "PurchaseOrderLine_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "CustomerPayment" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "number" TEXT NOT NULL,
    "externalReference" TEXT,
    "customerId" TEXT NOT NULL,
    "date" DATE NOT NULL,
    "amount" DECIMAL(18,2) NOT NULL,
    "method" "PaymentMethod" NOT NULL DEFAULT 'BANK',
    "reference" TEXT,
    "notes" TEXT,
    "proofStorageKey" TEXT,
    "proofFileName" TEXT,
    "proofMimeType" TEXT,
    "proofSizeBytes" INTEGER,
    "status" "PaymentStatus" NOT NULL DEFAULT 'POSTED',
    "journalId" TEXT,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "CustomerPayment_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "CustomerPaymentApplication" (
    "id" TEXT NOT NULL,
    "paymentId" TEXT NOT NULL,
    "invoiceId" TEXT,
    "amount" DECIMAL(18,2) NOT NULL,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT "CustomerPaymentApplication_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "SupplierPayment" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "number" TEXT NOT NULL,
    "supplierId" TEXT NOT NULL,
    "date" DATE NOT NULL,
    "amount" DECIMAL(18,2) NOT NULL,
    "method" "PaymentMethod" NOT NULL DEFAULT 'BANK',
    "reference" TEXT,
    "notes" TEXT,
    "status" "PaymentStatus" NOT NULL DEFAULT 'POSTED',
    "journalId" TEXT,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "SupplierPayment_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "SupplierPaymentApplication" (
    "id" TEXT NOT NULL,
    "paymentId" TEXT NOT NULL,
    "invoiceId" TEXT NOT NULL,
    "amount" DECIMAL(18,2) NOT NULL,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT "SupplierPaymentApplication_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "StockMovement" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "itemId" TEXT NOT NULL,
    "type" "StockMovementType" NOT NULL,
    "quantity" DECIMAL(18,4) NOT NULL,
    "unitCost" DECIMAL(18,4) NOT NULL DEFAULT 0,
    "reference" TEXT,
    "notes" TEXT,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT "StockMovement_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "EinvoiceConfig" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "environment" "EinvoiceEnvironment" NOT NULL DEFAULT 'SANDBOX',
    "clientId" TEXT NOT NULL,
    "clientSecret" TEXT NOT NULL,
    "taxpayerTin" TEXT NOT NULL,
    "taxpayerBrn" TEXT,
    "taxpayerName" TEXT,
    "certPath" TEXT,
    "certPassphrase" TEXT,
    "active" BOOLEAN NOT NULL DEFAULT true,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "EinvoiceConfig_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "EinvoiceSubmission" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "invoiceId" TEXT,
    "creditNoteId" TEXT,
    "documentType" TEXT NOT NULL,
    "documentVersion" TEXT NOT NULL DEFAULT '1.1',
    "format" TEXT NOT NULL DEFAULT 'JSON',
    "environment" "EinvoiceEnvironment" NOT NULL,
    "payloadHash" TEXT,
    "payload" TEXT NOT NULL,
    "submissionUid" TEXT,
    "acceptedDocuments" JSONB,
    "rejectedDocuments" JSONB,
    "documentStatus" INTEGER,
    "errorMessage" TEXT,
    "attempts" INTEGER NOT NULL DEFAULT 0,
    "submittedAt" TIMESTAMP(3),
    "completedAt" TIMESTAMP(3),
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "EinvoiceSubmission_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "BankAccount" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "name" TEXT NOT NULL,
    "bankName" TEXT,
    "accountNumber" TEXT,
    "glAccountCode" TEXT NOT NULL DEFAULT '1100',
    "currency" TEXT NOT NULL DEFAULT 'MYR',
    "openingBalance" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "active" BOOLEAN NOT NULL DEFAULT true,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "BankAccount_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "BankReconciliation" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "bankAccountId" TEXT NOT NULL,
    "statementDate" DATE NOT NULL,
    "statementBalance" DECIMAL(18,2) NOT NULL,
    "status" "BankReconciliationStatus" NOT NULL DEFAULT 'DRAFT',
    "createdById" TEXT,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "BankReconciliation_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "BankStatementLine" (
    "id" TEXT NOT NULL,
    "reconciliationId" TEXT NOT NULL,
    "transactionDate" DATE NOT NULL,
    "description" TEXT NOT NULL,
    "reference" TEXT,
    "amount" DECIMAL(18,2) NOT NULL,
    "matchedJournalLineId" TEXT,
    "matchedAt" TIMESTAMP(3),
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT "BankStatementLine_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "CreditNote" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "customerId" TEXT NOT NULL,
    "invoiceId" TEXT,
    "number" TEXT NOT NULL,
    "date" DATE NOT NULL,
    "reason" TEXT,
    "currency" TEXT NOT NULL DEFAULT 'MYR',
    "subtotal" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "taxTotal" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "total" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "status" "CreditNoteStatus" NOT NULL DEFAULT 'ISSUED',
    "notes" TEXT,
    "einvoiceStatus" "EinvoiceStatus" NOT NULL DEFAULT 'NOT_SUBMITTED',
    "einvoiceUuid" TEXT,
    "einvoiceLongId" TEXT,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "CreditNote_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "CreditNoteLine" (
    "id" TEXT NOT NULL,
    "creditNoteId" TEXT NOT NULL,
    "itemId" TEXT,
    "description" TEXT NOT NULL,
    "quantity" DECIMAL(18,4) NOT NULL,
    "unitPrice" DECIMAL(18,4) NOT NULL,
    "discount" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "taxCodeId" TEXT,
    "taxAmount" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "subtotal" DECIMAL(18,2) NOT NULL,
    "total" DECIMAL(18,2) NOT NULL,
    "lineNo" INTEGER NOT NULL,

    CONSTRAINT "CreditNoteLine_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "DebitNote" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "supplierId" TEXT NOT NULL,
    "invoiceId" TEXT,
    "number" TEXT NOT NULL,
    "date" DATE NOT NULL,
    "reason" TEXT,
    "currency" TEXT NOT NULL DEFAULT 'MYR',
    "subtotal" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "taxTotal" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "total" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "status" "DebitNoteStatus" NOT NULL DEFAULT 'ISSUED',
    "notes" TEXT,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "DebitNote_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "DebitNoteLine" (
    "id" TEXT NOT NULL,
    "debitNoteId" TEXT NOT NULL,
    "itemId" TEXT,
    "description" TEXT NOT NULL,
    "quantity" DECIMAL(18,4) NOT NULL,
    "unitPrice" DECIMAL(18,4) NOT NULL,
    "discount" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "taxCodeId" TEXT,
    "taxAmount" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "subtotal" DECIMAL(18,2) NOT NULL,
    "total" DECIMAL(18,2) NOT NULL,
    "lineNo" INTEGER NOT NULL,

    CONSTRAINT "DebitNoteLine_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "RecurringInvoice" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "customerId" TEXT NOT NULL,
    "name" TEXT NOT NULL,
    "frequency" "RecurringFrequency" NOT NULL,
    "startDate" DATE NOT NULL,
    "endDate" DATE,
    "nextRunDate" DATE NOT NULL,
    "lastRunDate" DATE,
    "currency" TEXT NOT NULL DEFAULT 'MYR',
    "notes" TEXT,
    "active" BOOLEAN NOT NULL DEFAULT true,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "RecurringInvoice_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "RecurringInvoiceLine" (
    "id" TEXT NOT NULL,
    "recurringId" TEXT NOT NULL,
    "itemId" TEXT,
    "description" TEXT NOT NULL,
    "quantity" DECIMAL(18,4) NOT NULL,
    "unitPrice" DECIMAL(18,4) NOT NULL,
    "taxCodeId" TEXT,
    "lineNo" INTEGER NOT NULL,

    CONSTRAINT "RecurringInvoiceLine_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "AuditLog" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "userId" TEXT,
    "entity" TEXT NOT NULL,
    "entityId" TEXT NOT NULL,
    "action" TEXT NOT NULL,
    "payload" JSONB,
    "message" TEXT,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT "AuditLog_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "document_sequence" (
    "id" UUID NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "prefix" TEXT NOT NULL,
    "nextValue" INTEGER NOT NULL DEFAULT 1,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "document_sequence_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "AtlasFinanceDocumentNumber" (
    "id" VARCHAR(36) NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "branchId" VARCHAR(36),
    "branchKey" VARCHAR(36) NOT NULL DEFAULT 'DEFAULT',
    "documentType" VARCHAR(20) NOT NULL,
    "prefix" VARCHAR(24) NOT NULL,
    "suffix" VARCHAR(24) NOT NULL DEFAULT '',
    "nextNumber" INTEGER NOT NULL DEFAULT 1,
    "numberWidth" INTEGER NOT NULL DEFAULT 5,
    "includeYear" BOOLEAN NOT NULL DEFAULT false,
    "editableOnEntry" BOOLEAN NOT NULL DEFAULT false,
    "createdAt" TIMESTAMPTZ(6) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMPTZ(6) NOT NULL,

    CONSTRAINT "AtlasFinanceDocumentNumber_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "TravelPackage" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "code" TEXT NOT NULL,
    "name" TEXT NOT NULL,
    "destination" TEXT NOT NULL,
    "region" TEXT,
    "durationDays" INTEGER NOT NULL,
    "durationNights" INTEGER NOT NULL,
    "currency" TEXT NOT NULL DEFAULT 'MYR',
    "listPrice" DECIMAL(18,2) NOT NULL,
    "promoPrice" DECIMAL(18,2),
    "defaultMinPax" INTEGER,
    "defaultMaxPax" INTEGER,
    "commissionType" "TravelCommissionType" NOT NULL DEFAULT 'PERCENT',
    "commissionValue" DECIMAL(9,4) NOT NULL DEFAULT 0,
    "commissionUnit" "TravelCommissionUnit" NOT NULL DEFAULT 'PER_TRAVELER',
    "benefits" TEXT[] DEFAULT ARRAY[]::TEXT[],
    "exclusions" TEXT[] DEFAULT ARRAY[]::TEXT[],
    "specialRequirements" TEXT,
    "route" TEXT[] DEFAULT ARRAY[]::TEXT[],
    "sourceUrl" TEXT,
    "sourceCheckedAt" TIMESTAMP(3),
    "active" BOOLEAN NOT NULL DEFAULT true,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "TravelPackage_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "TravelPackageInvoiceComponent" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "packageId" TEXT NOT NULL,
    "type" "TravelInvoiceComponentType" NOT NULL,
    "description" TEXT NOT NULL,
    "unitListPrice" DECIMAL(18,2) NOT NULL,
    "sortOrder" INTEGER NOT NULL,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "TravelPackageInvoiceComponent_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "TravelDeparture" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "packageId" TEXT NOT NULL,
    "departureDate" DATE NOT NULL,
    "returnDate" DATE NOT NULL,
    "minimumPax" INTEGER NOT NULL,
    "maximumPax" INTEGER,
    "status" "TravelDepartureStatus" NOT NULL DEFAULT 'PLANNED',
    "instructions" TEXT,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "TravelDeparture_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "TravelCustomer" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "name" TEXT NOT NULL,
    "email" TEXT,
    "phone" TEXT,
    "notes" TEXT,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "TravelCustomer_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "TravelEnquiry" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "reference" TEXT NOT NULL,
    "customerName" TEXT NOT NULL,
    "email" TEXT,
    "phone" TEXT,
    "source" TEXT,
    "requestedDestination" TEXT,
    "requestedTravelDate" DATE,
    "travelers" INTEGER NOT NULL DEFAULT 1,
    "notes" TEXT,
    "followUpAt" TIMESTAMP(3),
    "status" "TravelEnquiryStatus" NOT NULL DEFAULT 'NEW',
    "assignedToUserId" TEXT NOT NULL,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "TravelEnquiry_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "TravelItineraryDay" (
    "id" TEXT NOT NULL,
    "packageId" TEXT NOT NULL,
    "dayNumber" INTEGER NOT NULL,
    "title" TEXT NOT NULL,
    "description" TEXT NOT NULL,
    "meals" TEXT,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "TravelItineraryDay_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "TravelBooking" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "reference" TEXT NOT NULL,
    "customerId" TEXT NOT NULL,
    "packageId" TEXT NOT NULL,
    "departureId" TEXT,
    "requestedDepartureDate" DATE,
    "enquiryId" TEXT,
    "salesUserId" TEXT NOT NULL,
    "status" "TravelBookingStatus" NOT NULL DEFAULT 'LEAD',
    "travelers" INTEGER NOT NULL DEFAULT 1,
    "listUnitPrice" DECIMAL(18,2) NOT NULL,
    "discountPerTraveler" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "extraItems" JSONB NOT NULL DEFAULT '[]',
    "total" DECIMAL(18,2) NOT NULL,
    "commissionType" "TravelCommissionType" NOT NULL,
    "commissionValue" DECIMAL(9,4) NOT NULL,
    "commissionUnit" "TravelCommissionUnit" NOT NULL,
    "commissionAmount" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "commissionStatus" "TravelCommissionStatus" NOT NULL DEFAULT 'PENDING',
    "financeInvoiceId" TEXT,
    "financeInvoiceNumber" TEXT,
    "financeSyncError" TEXT,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "TravelBooking_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "TourCostSheet" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "departureId" TEXT NOT NULL,
    "sellingCurrency" TEXT NOT NULL DEFAULT 'MYR',
    "notes" TEXT,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "TourCostSheet_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "TourCostComponent" (
    "id" TEXT NOT NULL,
    "costSheetId" TEXT NOT NULL,
    "type" "TourCostComponentType" NOT NULL,
    "name" TEXT NOT NULL,
    "supplierName" TEXT,
    "costBasis" "TourCostBasis" NOT NULL DEFAULT 'FIXED',
    "quantity" DECIMAL(18,4) NOT NULL DEFAULT 1,
    "originalCurrency" TEXT NOT NULL DEFAULT 'MYR',
    "unitCostOriginal" DECIMAL(18,4) NOT NULL,
    "lockedFxRate" DECIMAL(18,8) NOT NULL DEFAULT 1,
    "currentFxRate" DECIMAL(18,8),
    "fxCheckedAt" TIMESTAMP(3),
    "notes" TEXT,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "TourCostComponent_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "TourAllotment" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "departureId" TEXT NOT NULL,
    "type" "TourAllotmentType" NOT NULL,
    "supplierName" TEXT NOT NULL,
    "reference" TEXT,
    "blockedQuantity" INTEGER NOT NULL,
    "releasedQuantity" INTEGER NOT NULL DEFAULT 0,
    "depositCurrency" TEXT NOT NULL DEFAULT 'MYR',
    "depositAmount" DECIMAL(18,2) NOT NULL DEFAULT 0,
    "materializationDate" DATE,
    "releaseDeadlineDate" DATE NOT NULL,
    "status" "TourAllotmentStatus" NOT NULL DEFAULT 'ACTIVE',
    "notes" TEXT,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "TourAllotment_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "TravelBookingPayment" (
    "id" TEXT NOT NULL,
    "bookingId" TEXT NOT NULL,
    "financePaymentId" TEXT NOT NULL,
    "paymentNumber" TEXT NOT NULL,
    "amount" DECIMAL(18,2) NOT NULL,
    "date" DATE NOT NULL,
    "method" "PaymentMethod" NOT NULL,
    "reference" TEXT,
    "proofStorageKey" TEXT,
    "proofFileName" TEXT,
    "proofMimeType" TEXT,
    "proofSizeBytes" INTEGER,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT "TravelBookingPayment_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "TravelUnallocatedDeposit" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "customerId" TEXT NOT NULL,
    "bookingId" TEXT,
    "financePaymentId" TEXT NOT NULL,
    "paymentNumber" TEXT NOT NULL,
    "amount" DECIMAL(18,2) NOT NULL,
    "date" DATE NOT NULL,
    "method" "PaymentMethod" NOT NULL,
    "reference" TEXT,
    "notes" TEXT,
    "proofStorageKey" TEXT,
    "proofFileName" TEXT,
    "proofMimeType" TEXT,
    "proofSizeBytes" INTEGER,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT "TravelUnallocatedDeposit_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "TravelQuoteRevision" (
    "id" TEXT NOT NULL,
    "bookingId" TEXT NOT NULL,
    "version" INTEGER NOT NULL,
    "tokenHash" TEXT NOT NULL,
    "snapshot" JSONB NOT NULL,
    "status" TEXT NOT NULL DEFAULT 'SENT',
    "expiresAt" TIMESTAMP(3) NOT NULL,
    "respondedAt" TIMESTAMP(3),
    "respondent" TEXT,
    "createdById" TEXT NOT NULL,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT "TravelQuoteRevision_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "TravelDepositAllocation" (
    "id" TEXT NOT NULL,
    "depositId" TEXT NOT NULL,
    "bookingId" TEXT NOT NULL,
    "financePaymentApplicationId" TEXT NOT NULL,
    "amount" DECIMAL(18,2) NOT NULL,
    "journalId" TEXT,
    "createdById" TEXT NOT NULL,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT "TravelDepositAllocation_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "TravelPassenger" (
    "id" TEXT NOT NULL,
    "bookingId" TEXT NOT NULL,
    "fullName" TEXT NOT NULL,
    "category" TEXT NOT NULL DEFAULT 'ADULT',
    "gender" TEXT,
    "dateOfBirth" DATE,
    "nationality" TEXT,
    "visaStatus" TEXT NOT NULL DEFAULT 'NOT_REQUIRED',
    "passportChecked" BOOLEAN NOT NULL DEFAULT false,
    "visaDocsChecked" BOOLEAN NOT NULL DEFAULT false,
    "ticketChecked" BOOLEAN NOT NULL DEFAULT false,
    "notes" TEXT,
    "roomId" TEXT,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "TravelPassenger_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "TravelRoom" (
    "id" TEXT NOT NULL,
    "departureId" TEXT NOT NULL,
    "label" TEXT NOT NULL,
    "capacity" INTEGER NOT NULL,
    "type" TEXT NOT NULL,
    "notes" TEXT,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "TravelRoom_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "TourSupplierBillMatch" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "departureId" TEXT NOT NULL,
    "componentId" TEXT,
    "supplierInvoiceId" TEXT NOT NULL,
    "amountOriginal" DECIMAL(18,2) NOT NULL,
    "fxRate" DECIMAL(18,8) NOT NULL,
    "amountMyr" DECIMAL(18,2) NOT NULL,
    "notes" TEXT,
    "createdById" TEXT NOT NULL,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT "TourSupplierBillMatch_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "TravelReminder" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "key" TEXT NOT NULL,
    "kind" TEXT NOT NULL,
    "title" TEXT NOT NULL,
    "detail" TEXT,
    "targetType" TEXT NOT NULL,
    "targetId" TEXT NOT NULL,
    "assigneeId" TEXT,
    "dueAt" TIMESTAMP(3) NOT NULL,
    "status" TEXT NOT NULL DEFAULT 'OPEN',
    "closedAt" TIMESTAMP(3),
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "TravelReminder_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "TravelWhatsAppMessage" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "bookingId" TEXT,
    "financeInvoiceId" TEXT,
    "financePaymentId" TEXT,
    "recipientName" TEXT NOT NULL,
    "recipientPhone" TEXT NOT NULL,
    "kind" "TravelWhatsappKind" NOT NULL,
    "body" TEXT NOT NULL,
    "status" "TravelWhatsappStatus" NOT NULL DEFAULT 'TEST_SENT',
    "createdByUserId" TEXT NOT NULL,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT "TravelWhatsAppMessage_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "WhatsAppNumberMapping" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "phoneNumberId" TEXT NOT NULL,
    "displayPhoneNumber" TEXT NOT NULL,
    "assignedStaffId" TEXT,
    "targetPackageName" TEXT,
    "isActive" BOOLEAN NOT NULL DEFAULT true,
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "WhatsAppNumberMapping_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "TravelConversation" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "mappingId" TEXT NOT NULL,
    "customerPhone" TEXT NOT NULL,
    "customerName" TEXT,
    "enquiryId" TEXT,
    "assignedToUserId" TEXT,
    "status" "TravelConversationStatus" NOT NULL DEFAULT 'OPEN',
    "firstInboundAt" TIMESTAMP(3),
    "lastInboundAt" TIMESTAMP(3),
    "lastOutboundAt" TIMESTAMP(3),
    "firstStaffResponseAt" TIMESTAMP(3),
    "optedOutAt" TIMESTAMP(3),
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updatedAt" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "TravelConversation_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "TravelCommunicationLog" (
    "id" TEXT NOT NULL,
    "accountBookId" TEXT NOT NULL,
    "conversationId" TEXT NOT NULL,
    "enquiryId" TEXT,
    "senderType" "TravelCommunicationSender" NOT NULL,
    "providerMessageId" TEXT,
    "messageType" TEXT NOT NULL,
    "body" TEXT NOT NULL,
    "status" "TravelCommunicationStatus" NOT NULL DEFAULT 'RECEIVED',
    "createdByUserId" TEXT,
    "sentAt" TIMESTAMP(3),
    "createdAt" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT "TravelCommunicationLog_pkey" PRIMARY KEY ("id")
);

-- CreateIndex
CREATE UNIQUE INDEX "AccountBook_code_key" ON "AccountBook"("code");

-- CreateIndex
CREATE INDEX "AtlasCompanyMembership_userId_active_idx" ON "AtlasCompanyMembership"("userId", "active");

-- CreateIndex
CREATE UNIQUE INDEX "AtlasCompanyMembership_accountBookId_userId_key" ON "AtlasCompanyMembership"("accountBookId", "userId");

-- CreateIndex
CREATE INDEX "AtlasBranch_accountBookId_active_idx" ON "AtlasBranch"("accountBookId", "active");

-- CreateIndex
CREATE UNIQUE INDEX "AtlasBranch_accountBookId_code_key" ON "AtlasBranch"("accountBookId", "code");

-- CreateIndex
CREATE INDEX "AtlasEmployee_accountBookId_branchId_employmentStatus_idx" ON "AtlasEmployee"("accountBookId", "branchId", "employmentStatus");

-- CreateIndex
CREATE UNIQUE INDEX "AtlasEmployee_accountBookId_employeeNo_key" ON "AtlasEmployee"("accountBookId", "employeeNo");

-- CreateIndex
CREATE UNIQUE INDEX "AtlasEmployee_accountBookId_userId_key" ON "AtlasEmployee"("accountBookId", "userId");

-- CreateIndex
CREATE UNIQUE INDEX "AtlasPayrollRun_accountBookId_year_month_key" ON "AtlasPayrollRun"("accountBookId", "year", "month");

-- CreateIndex
CREATE UNIQUE INDEX "AtlasPayrollLine_payrollRunId_employeeId_key" ON "AtlasPayrollLine"("payrollRunId", "employeeId");

-- CreateIndex
CREATE INDEX "AtlasPayrollOpeningBalance_accountBookId_year_idx" ON "AtlasPayrollOpeningBalance"("accountBookId", "year");

-- CreateIndex
CREATE UNIQUE INDEX "AtlasPayrollOpeningBalance_accountBookId_employeeId_year_key" ON "AtlasPayrollOpeningBalance"("accountBookId", "employeeId", "year");

-- CreateIndex
CREATE INDEX "AtlasStatutoryAnnualReport_accountBookId_year_idx" ON "AtlasStatutoryAnnualReport"("accountBookId", "year");

-- CreateIndex
CREATE UNIQUE INDEX "AtlasStatutoryAnnualReport_accountBookId_employeeId_year_key" ON "AtlasStatutoryAnnualReport"("accountBookId", "employeeId", "year");

-- CreateIndex
CREATE UNIQUE INDEX "AtlasStatutoryFiling_accountBookId_year_formType_key" ON "AtlasStatutoryFiling"("accountBookId", "year", "formType");

-- CreateIndex
CREATE UNIQUE INDEX "AtlasHrSetting_accountBookId_key_key" ON "AtlasHrSetting"("accountBookId", "key");

-- CreateIndex
CREATE INDEX "AtlasHrLeaveRequest_accountBookId_status_startDate_idx" ON "AtlasHrLeaveRequest"("accountBookId", "status", "startDate");

-- CreateIndex
CREATE INDEX "AtlasHrClaim_accountBookId_status_claimDate_idx" ON "AtlasHrClaim"("accountBookId", "status", "claimDate");

-- CreateIndex
CREATE INDEX "AtlasHrAttendance_accountBookId_employeeId_clockIn_idx" ON "AtlasHrAttendance"("accountBookId", "employeeId", "clockIn");

-- CreateIndex
CREATE UNIQUE INDEX "TravelCompanyProfile_accountBookId_key" ON "TravelCompanyProfile"("accountBookId");

-- CreateIndex
CREATE UNIQUE INDEX "User_email_key" ON "User"("email");

-- CreateIndex
CREATE INDEX "Account_accountBookId_type_idx" ON "Account"("accountBookId", "type");

-- CreateIndex
CREATE UNIQUE INDEX "Account_accountBookId_code_key" ON "Account"("accountBookId", "code");

-- CreateIndex
CREATE UNIQUE INDEX "TaxCode_accountBookId_code_key" ON "TaxCode"("accountBookId", "code");

-- CreateIndex
CREATE UNIQUE INDEX "FiscalYear_accountBookId_year_key" ON "FiscalYear"("accountBookId", "year");

-- CreateIndex
CREATE INDEX "JournalEntry_accountBookId_date_idx" ON "JournalEntry"("accountBookId", "date");

-- CreateIndex
CREATE UNIQUE INDEX "JournalEntry_accountBookId_number_key" ON "JournalEntry"("accountBookId", "number");

-- CreateIndex
CREATE INDEX "JournalLine_accountId_idx" ON "JournalLine"("accountId");

-- CreateIndex
CREATE INDEX "Customer_accountBookId_name_idx" ON "Customer"("accountBookId", "name");

-- CreateIndex
CREATE UNIQUE INDEX "Customer_accountBookId_code_key" ON "Customer"("accountBookId", "code");

-- CreateIndex
CREATE UNIQUE INDEX "Customer_accountBookId_externalReference_key" ON "Customer"("accountBookId", "externalReference");

-- CreateIndex
CREATE INDEX "Supplier_accountBookId_name_idx" ON "Supplier"("accountBookId", "name");

-- CreateIndex
CREATE UNIQUE INDEX "Supplier_accountBookId_code_key" ON "Supplier"("accountBookId", "code");

-- CreateIndex
CREATE INDEX "CustomerInvoice_accountBookId_customerId_idx" ON "CustomerInvoice"("accountBookId", "customerId");

-- CreateIndex
CREATE INDEX "CustomerInvoice_accountBookId_date_idx" ON "CustomerInvoice"("accountBookId", "date");

-- CreateIndex
CREATE INDEX "CustomerInvoice_einvoiceStatus_idx" ON "CustomerInvoice"("einvoiceStatus");

-- CreateIndex
CREATE UNIQUE INDEX "CustomerInvoice_accountBookId_number_key" ON "CustomerInvoice"("accountBookId", "number");

-- CreateIndex
CREATE UNIQUE INDEX "CustomerInvoice_accountBookId_externalReference_key" ON "CustomerInvoice"("accountBookId", "externalReference");

-- CreateIndex
CREATE INDEX "SupplierInvoice_accountBookId_supplierId_idx" ON "SupplierInvoice"("accountBookId", "supplierId");
CREATE INDEX "SupplierInvoice_departureId_index" ON "SupplierInvoice"("departureId");

-- CreateIndex
CREATE UNIQUE INDEX "SupplierInvoice_accountBookId_number_key" ON "SupplierInvoice"("accountBookId", "number");

-- CreateIndex
CREATE INDEX "Item_accountBookId_name_idx" ON "Item"("accountBookId", "name");

-- CreateIndex
CREATE UNIQUE INDEX "Item_accountBookId_code_key" ON "Item"("accountBookId", "code");

-- CreateIndex
CREATE INDEX "SalesOrder_accountBookId_customerId_idx" ON "SalesOrder"("accountBookId", "customerId");

-- CreateIndex
CREATE UNIQUE INDEX "SalesOrder_accountBookId_number_key" ON "SalesOrder"("accountBookId", "number");

-- CreateIndex
CREATE INDEX "PurchaseOrder_accountBookId_supplierId_idx" ON "PurchaseOrder"("accountBookId", "supplierId");

-- CreateIndex
CREATE UNIQUE INDEX "PurchaseOrder_accountBookId_number_key" ON "PurchaseOrder"("accountBookId", "number");

-- CreateIndex
CREATE INDEX "CustomerPayment_accountBookId_customerId_idx" ON "CustomerPayment"("accountBookId", "customerId");

-- CreateIndex
CREATE UNIQUE INDEX "CustomerPayment_accountBookId_number_key" ON "CustomerPayment"("accountBookId", "number");

-- CreateIndex
CREATE UNIQUE INDEX "CustomerPayment_accountBookId_externalReference_key" ON "CustomerPayment"("accountBookId", "externalReference");

-- CreateIndex
CREATE INDEX "CustomerPaymentApplication_paymentId_idx" ON "CustomerPaymentApplication"("paymentId");

-- CreateIndex
CREATE INDEX "CustomerPaymentApplication_invoiceId_idx" ON "CustomerPaymentApplication"("invoiceId");

-- CreateIndex
CREATE INDEX "SupplierPayment_accountBookId_supplierId_idx" ON "SupplierPayment"("accountBookId", "supplierId");

-- CreateIndex
CREATE UNIQUE INDEX "SupplierPayment_accountBookId_number_key" ON "SupplierPayment"("accountBookId", "number");

-- CreateIndex
CREATE INDEX "SupplierPaymentApplication_paymentId_idx" ON "SupplierPaymentApplication"("paymentId");

-- CreateIndex
CREATE INDEX "SupplierPaymentApplication_invoiceId_idx" ON "SupplierPaymentApplication"("invoiceId");

-- CreateIndex
CREATE INDEX "StockMovement_accountBookId_itemId_idx" ON "StockMovement"("accountBookId", "itemId");

-- CreateIndex
CREATE INDEX "StockMovement_accountBookId_createdAt_idx" ON "StockMovement"("accountBookId", "createdAt");

-- CreateIndex
CREATE UNIQUE INDEX "EinvoiceConfig_accountBookId_environment_key" ON "EinvoiceConfig"("accountBookId", "environment");

-- CreateIndex
CREATE INDEX "EinvoiceSubmission_accountBookId_invoiceId_idx" ON "EinvoiceSubmission"("accountBookId", "invoiceId");

-- CreateIndex
CREATE INDEX "EinvoiceSubmission_documentStatus_idx" ON "EinvoiceSubmission"("documentStatus");

-- CreateIndex
CREATE INDEX "BankAccount_accountBookId_idx" ON "BankAccount"("accountBookId");

-- CreateIndex
CREATE UNIQUE INDEX "BankAccount_accountBookId_name_key" ON "BankAccount"("accountBookId", "name");

-- CreateIndex
CREATE INDEX "BankReconciliation_accountBookId_bankAccountId_statementDat_idx" ON "BankReconciliation"("accountBookId", "bankAccountId", "statementDate");

-- CreateIndex
CREATE INDEX "BankStatementLine_reconciliationId_transactionDate_idx" ON "BankStatementLine"("reconciliationId", "transactionDate");

-- CreateIndex
CREATE INDEX "BankStatementLine_matchedJournalLineId_idx" ON "BankStatementLine"("matchedJournalLineId");

-- CreateIndex
CREATE INDEX "CreditNote_accountBookId_customerId_idx" ON "CreditNote"("accountBookId", "customerId");

-- CreateIndex
CREATE INDEX "CreditNote_accountBookId_date_idx" ON "CreditNote"("accountBookId", "date");

-- CreateIndex
CREATE UNIQUE INDEX "CreditNote_accountBookId_number_key" ON "CreditNote"("accountBookId", "number");

-- CreateIndex
CREATE INDEX "DebitNote_accountBookId_supplierId_idx" ON "DebitNote"("accountBookId", "supplierId");

-- CreateIndex
CREATE UNIQUE INDEX "DebitNote_accountBookId_number_key" ON "DebitNote"("accountBookId", "number");

-- CreateIndex
CREATE INDEX "RecurringInvoice_accountBookId_customerId_idx" ON "RecurringInvoice"("accountBookId", "customerId");

-- CreateIndex
CREATE INDEX "RecurringInvoice_accountBookId_nextRunDate_idx" ON "RecurringInvoice"("accountBookId", "nextRunDate");

-- CreateIndex
CREATE INDEX "AuditLog_accountBookId_entity_entityId_idx" ON "AuditLog"("accountBookId", "entity", "entityId");

-- CreateIndex
CREATE INDEX "AuditLog_accountBookId_createdAt_idx" ON "AuditLog"("accountBookId", "createdAt");

-- CreateIndex
CREATE UNIQUE INDEX "document_sequence_accountBookId_prefix_key" ON "document_sequence"("accountBookId", "prefix");

-- CreateIndex
CREATE INDEX "AtlasFinanceDocumentNumber_accountBookId_documentType_idx" ON "AtlasFinanceDocumentNumber"("accountBookId", "documentType");

-- CreateIndex
CREATE UNIQUE INDEX "atlas_fin_doc_no_scope_type_uq" ON "AtlasFinanceDocumentNumber"("accountBookId", "branchKey", "documentType");

-- CreateIndex
CREATE INDEX "TravelPackage_accountBookId_active_name_idx" ON "TravelPackage"("accountBookId", "active", "name");

-- CreateIndex
CREATE UNIQUE INDEX "TravelPackage_accountBookId_code_key" ON "TravelPackage"("accountBookId", "code");

-- CreateIndex
CREATE INDEX "TravelPackageInvoiceComponent_accountBookId_packageId_idx" ON "TravelPackageInvoiceComponent"("accountBookId", "packageId");

-- CreateIndex
CREATE UNIQUE INDEX "TravelPackageInvoiceComponent_packageId_sortOrder_key" ON "TravelPackageInvoiceComponent"("packageId", "sortOrder");

-- CreateIndex
CREATE INDEX "TravelDeparture_accountBookId_departureDate_status_idx" ON "TravelDeparture"("accountBookId", "departureDate", "status");

-- CreateIndex
CREATE INDEX "TravelDeparture_packageId_departureDate_idx" ON "TravelDeparture"("packageId", "departureDate");

-- CreateIndex
CREATE INDEX "TravelCustomer_accountBookId_name_idx" ON "TravelCustomer"("accountBookId", "name");

-- CreateIndex
CREATE INDEX "TravelCustomer_accountBookId_email_idx" ON "TravelCustomer"("accountBookId", "email");

-- CreateIndex
CREATE UNIQUE INDEX "TravelEnquiry_reference_key" ON "TravelEnquiry"("reference");

-- CreateIndex
CREATE INDEX "TravelEnquiry_accountBookId_status_followUpAt_idx" ON "TravelEnquiry"("accountBookId", "status", "followUpAt");

-- CreateIndex
CREATE INDEX "TravelEnquiry_assignedToUserId_status_followUpAt_idx" ON "TravelEnquiry"("assignedToUserId", "status", "followUpAt");

-- CreateIndex
CREATE INDEX "TravelItineraryDay_packageId_dayNumber_idx" ON "TravelItineraryDay"("packageId", "dayNumber");

-- CreateIndex
CREATE UNIQUE INDEX "TravelItineraryDay_packageId_dayNumber_key" ON "TravelItineraryDay"("packageId", "dayNumber");

-- CreateIndex
CREATE UNIQUE INDEX "TravelBooking_reference_key" ON "TravelBooking"("reference");

-- CreateIndex
CREATE UNIQUE INDEX "TravelBooking_financeInvoiceId_key" ON "TravelBooking"("financeInvoiceId");

-- CreateIndex
CREATE INDEX "TravelBooking_accountBookId_status_createdAt_idx" ON "TravelBooking"("accountBookId", "status", "createdAt");

-- CreateIndex
CREATE INDEX "TravelBooking_salesUserId_commissionStatus_idx" ON "TravelBooking"("salesUserId", "commissionStatus");

-- CreateIndex
CREATE INDEX "TravelBooking_departureId_status_idx" ON "TravelBooking"("departureId", "status");

-- CreateIndex
CREATE INDEX "TravelBooking_enquiryId_idx" ON "TravelBooking"("enquiryId");

-- CreateIndex
CREATE UNIQUE INDEX "TourCostSheet_departureId_key" ON "TourCostSheet"("departureId");

-- CreateIndex
CREATE INDEX "TourCostSheet_accountBookId_departureId_idx" ON "TourCostSheet"("accountBookId", "departureId");

-- CreateIndex
CREATE INDEX "TourCostComponent_costSheetId_type_idx" ON "TourCostComponent"("costSheetId", "type");

-- CreateIndex
CREATE INDEX "TourAllotment_accountBookId_releaseDeadlineDate_status_idx" ON "TourAllotment"("accountBookId", "releaseDeadlineDate", "status");

-- CreateIndex
CREATE INDEX "TourAllotment_departureId_type_idx" ON "TourAllotment"("departureId", "type");

-- CreateIndex
CREATE UNIQUE INDEX "TravelBookingPayment_financePaymentId_key" ON "TravelBookingPayment"("financePaymentId");

-- CreateIndex
CREATE INDEX "TravelBookingPayment_bookingId_date_idx" ON "TravelBookingPayment"("bookingId", "date");

-- CreateIndex
CREATE UNIQUE INDEX "TravelUnallocatedDeposit_financePaymentId_key" ON "TravelUnallocatedDeposit"("financePaymentId");

-- CreateIndex
CREATE INDEX "TravelUnallocatedDeposit_accountBookId_date_idx" ON "TravelUnallocatedDeposit"("accountBookId", "date");

-- CreateIndex
CREATE INDEX "TravelUnallocatedDeposit_customerId_date_idx" ON "TravelUnallocatedDeposit"("customerId", "date");

-- CreateIndex
CREATE INDEX "TravelUnallocatedDeposit_bookingId_idx" ON "TravelUnallocatedDeposit"("bookingId");

-- CreateIndex
CREATE UNIQUE INDEX "TravelQuoteRevision_tokenHash_key" ON "TravelQuoteRevision"("tokenHash");

-- CreateIndex
CREATE INDEX "TravelQuoteRevision_bookingId_status_idx" ON "TravelQuoteRevision"("bookingId", "status");

-- CreateIndex
CREATE UNIQUE INDEX "TravelQuoteRevision_bookingId_version_key" ON "TravelQuoteRevision"("bookingId", "version");

-- CreateIndex
CREATE UNIQUE INDEX "TravelDepositAllocation_financePaymentApplicationId_key" ON "TravelDepositAllocation"("financePaymentApplicationId");

-- CreateIndex
CREATE INDEX "TravelDepositAllocation_bookingId_idx" ON "TravelDepositAllocation"("bookingId");

-- CreateIndex
CREATE UNIQUE INDEX "TravelDepositAllocation_depositId_bookingId_key" ON "TravelDepositAllocation"("depositId", "bookingId");

-- CreateIndex
CREATE INDEX "TravelPassenger_bookingId_idx" ON "TravelPassenger"("bookingId");

-- CreateIndex
CREATE INDEX "TravelPassenger_roomId_idx" ON "TravelPassenger"("roomId");

-- CreateIndex
CREATE UNIQUE INDEX "TravelRoom_departureId_label_key" ON "TravelRoom"("departureId", "label");

-- CreateIndex
CREATE INDEX "TourSupplierBillMatch_accountBookId_supplierInvoiceId_idx" ON "TourSupplierBillMatch"("accountBookId", "supplierInvoiceId");

-- CreateIndex
CREATE INDEX "TourSupplierBillMatch_departureId_idx" ON "TourSupplierBillMatch"("departureId");

-- CreateIndex
CREATE UNIQUE INDEX "TravelReminder_key_key" ON "TravelReminder"("key");

-- CreateIndex
CREATE INDEX "TravelReminder_accountBookId_status_dueAt_idx" ON "TravelReminder"("accountBookId", "status", "dueAt");

-- CreateIndex
CREATE INDEX "TravelWhatsAppMessage_accountBookId_createdAt_idx" ON "TravelWhatsAppMessage"("accountBookId", "createdAt");

-- CreateIndex
CREATE INDEX "TravelWhatsAppMessage_bookingId_createdAt_idx" ON "TravelWhatsAppMessage"("bookingId", "createdAt");

-- CreateIndex
CREATE UNIQUE INDEX "WhatsAppNumberMapping_phoneNumberId_key" ON "WhatsAppNumberMapping"("phoneNumberId");

-- CreateIndex
CREATE INDEX "WhatsAppNumberMapping_accountBookId_isActive_idx" ON "WhatsAppNumberMapping"("accountBookId", "isActive");

-- CreateIndex
CREATE UNIQUE INDEX "WhatsAppNumberMapping_accountBookId_displayPhoneNumber_key" ON "WhatsAppNumberMapping"("accountBookId", "displayPhoneNumber");

-- CreateIndex
CREATE INDEX "TravelConversation_accountBookId_status_lastInboundAt_idx" ON "TravelConversation"("accountBookId", "status", "lastInboundAt");

-- CreateIndex
CREATE INDEX "TravelConversation_assignedToUserId_status_lastInboundAt_idx" ON "TravelConversation"("assignedToUserId", "status", "lastInboundAt");

-- CreateIndex
CREATE UNIQUE INDEX "TravelConversation_mappingId_customerPhone_key" ON "TravelConversation"("mappingId", "customerPhone");

-- CreateIndex
CREATE UNIQUE INDEX "TravelCommunicationLog_providerMessageId_key" ON "TravelCommunicationLog"("providerMessageId");

-- CreateIndex
CREATE INDEX "TravelCommunicationLog_accountBookId_createdAt_idx" ON "TravelCommunicationLog"("accountBookId", "createdAt");

-- CreateIndex
CREATE INDEX "TravelCommunicationLog_conversationId_createdAt_idx" ON "TravelCommunicationLog"("conversationId", "createdAt");

-- CreateIndex
CREATE INDEX "TravelCommunicationLog_enquiryId_createdAt_idx" ON "TravelCommunicationLog"("enquiryId", "createdAt");

-- AddForeignKey
ALTER TABLE "AtlasCompanyMembership" ADD CONSTRAINT "AtlasCompanyMembership_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "AtlasCompanyMembership" ADD CONSTRAINT "AtlasCompanyMembership_userId_fkey" FOREIGN KEY ("userId") REFERENCES "User"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "AtlasBranch" ADD CONSTRAINT "AtlasBranch_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "AtlasEmployee" ADD CONSTRAINT "AtlasEmployee_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "AtlasEmployee" ADD CONSTRAINT "AtlasEmployee_branchId_fkey" FOREIGN KEY ("branchId") REFERENCES "AtlasBranch"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "AtlasEmployee" ADD CONSTRAINT "AtlasEmployee_userId_fkey" FOREIGN KEY ("userId") REFERENCES "User"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "AtlasPayrollRun" ADD CONSTRAINT "AtlasPayrollRun_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "AtlasPayrollLine" ADD CONSTRAINT "AtlasPayrollLine_payrollRunId_fkey" FOREIGN KEY ("payrollRunId") REFERENCES "AtlasPayrollRun"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "AtlasPayrollLine" ADD CONSTRAINT "AtlasPayrollLine_employeeId_fkey" FOREIGN KEY ("employeeId") REFERENCES "AtlasEmployee"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "AtlasPayrollOpeningBalance" ADD CONSTRAINT "AtlasPayrollOpeningBalance_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "AtlasPayrollOpeningBalance" ADD CONSTRAINT "AtlasPayrollOpeningBalance_employeeId_fkey" FOREIGN KEY ("employeeId") REFERENCES "AtlasEmployee"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "AtlasStatutoryAnnualReport" ADD CONSTRAINT "AtlasStatutoryAnnualReport_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "AtlasStatutoryAnnualReport" ADD CONSTRAINT "AtlasStatutoryAnnualReport_employeeId_fkey" FOREIGN KEY ("employeeId") REFERENCES "AtlasEmployee"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "AtlasStatutoryFiling" ADD CONSTRAINT "AtlasStatutoryFiling_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "AtlasHrSetting" ADD CONSTRAINT "AtlasHrSetting_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "AtlasHrLeaveRequest" ADD CONSTRAINT "AtlasHrLeaveRequest_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "AtlasHrLeaveRequest" ADD CONSTRAINT "AtlasHrLeaveRequest_employeeId_fkey" FOREIGN KEY ("employeeId") REFERENCES "AtlasEmployee"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "AtlasHrClaim" ADD CONSTRAINT "AtlasHrClaim_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "AtlasHrClaim" ADD CONSTRAINT "AtlasHrClaim_employeeId_fkey" FOREIGN KEY ("employeeId") REFERENCES "AtlasEmployee"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "AtlasHrAttendance" ADD CONSTRAINT "AtlasHrAttendance_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "AtlasHrAttendance" ADD CONSTRAINT "AtlasHrAttendance_employeeId_fkey" FOREIGN KEY ("employeeId") REFERENCES "AtlasEmployee"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TravelCompanyProfile" ADD CONSTRAINT "TravelCompanyProfile_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "User" ADD CONSTRAINT "User_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "Account" ADD CONSTRAINT "Account_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "Account" ADD CONSTRAINT "Account_parentId_fkey" FOREIGN KEY ("parentId") REFERENCES "Account"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "Account" ADD CONSTRAINT "Account_taxCodeId_fkey" FOREIGN KEY ("taxCodeId") REFERENCES "TaxCode"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TaxCode" ADD CONSTRAINT "TaxCode_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "FiscalYear" ADD CONSTRAINT "FiscalYear_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "JournalEntry" ADD CONSTRAINT "JournalEntry_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "JournalEntry" ADD CONSTRAINT "JournalEntry_fiscalYearId_fkey" FOREIGN KEY ("fiscalYearId") REFERENCES "FiscalYear"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "JournalLine" ADD CONSTRAINT "JournalLine_journalId_fkey" FOREIGN KEY ("journalId") REFERENCES "JournalEntry"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "JournalLine" ADD CONSTRAINT "JournalLine_accountId_fkey" FOREIGN KEY ("accountId") REFERENCES "Account"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "Customer" ADD CONSTRAINT "Customer_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "Supplier" ADD CONSTRAINT "Supplier_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "CustomerInvoice" ADD CONSTRAINT "CustomerInvoice_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "CustomerInvoice" ADD CONSTRAINT "CustomerInvoice_customerId_fkey" FOREIGN KEY ("customerId") REFERENCES "Customer"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "CustomerInvoiceLine" ADD CONSTRAINT "CustomerInvoiceLine_invoiceId_fkey" FOREIGN KEY ("invoiceId") REFERENCES "CustomerInvoice"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "CustomerInvoiceLine" ADD CONSTRAINT "CustomerInvoiceLine_itemId_fkey" FOREIGN KEY ("itemId") REFERENCES "Item"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "CustomerInvoiceLine" ADD CONSTRAINT "CustomerInvoiceLine_taxCodeId_fkey" FOREIGN KEY ("taxCodeId") REFERENCES "TaxCode"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "SupplierInvoice" ADD CONSTRAINT "SupplierInvoice_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "SupplierInvoice" ADD CONSTRAINT "SupplierInvoice_supplierId_fkey" FOREIGN KEY ("supplierId") REFERENCES "Supplier"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "SupplierInvoiceLine" ADD CONSTRAINT "SupplierInvoiceLine_invoiceId_fkey" FOREIGN KEY ("invoiceId") REFERENCES "SupplierInvoice"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "SupplierInvoiceLine" ADD CONSTRAINT "SupplierInvoiceLine_itemId_fkey" FOREIGN KEY ("itemId") REFERENCES "Item"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "SupplierInvoiceLine" ADD CONSTRAINT "SupplierInvoiceLine_taxCodeId_fkey" FOREIGN KEY ("taxCodeId") REFERENCES "TaxCode"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "Item" ADD CONSTRAINT "Item_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "SalesOrder" ADD CONSTRAINT "SalesOrder_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "SalesOrder" ADD CONSTRAINT "SalesOrder_customerId_fkey" FOREIGN KEY ("customerId") REFERENCES "Customer"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "SalesOrderLine" ADD CONSTRAINT "SalesOrderLine_orderId_fkey" FOREIGN KEY ("orderId") REFERENCES "SalesOrder"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "SalesOrderLine" ADD CONSTRAINT "SalesOrderLine_itemId_fkey" FOREIGN KEY ("itemId") REFERENCES "Item"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "SalesOrderLine" ADD CONSTRAINT "SalesOrderLine_taxCodeId_fkey" FOREIGN KEY ("taxCodeId") REFERENCES "TaxCode"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "PurchaseOrder" ADD CONSTRAINT "PurchaseOrder_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "PurchaseOrder" ADD CONSTRAINT "PurchaseOrder_supplierId_fkey" FOREIGN KEY ("supplierId") REFERENCES "Supplier"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "PurchaseOrderLine" ADD CONSTRAINT "PurchaseOrderLine_orderId_fkey" FOREIGN KEY ("orderId") REFERENCES "PurchaseOrder"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "PurchaseOrderLine" ADD CONSTRAINT "PurchaseOrderLine_itemId_fkey" FOREIGN KEY ("itemId") REFERENCES "Item"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "PurchaseOrderLine" ADD CONSTRAINT "PurchaseOrderLine_taxCodeId_fkey" FOREIGN KEY ("taxCodeId") REFERENCES "TaxCode"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "CustomerPayment" ADD CONSTRAINT "CustomerPayment_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "CustomerPayment" ADD CONSTRAINT "CustomerPayment_customerId_fkey" FOREIGN KEY ("customerId") REFERENCES "Customer"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "CustomerPayment" ADD CONSTRAINT "CustomerPayment_journalId_fkey" FOREIGN KEY ("journalId") REFERENCES "JournalEntry"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "CustomerPaymentApplication" ADD CONSTRAINT "CustomerPaymentApplication_paymentId_fkey" FOREIGN KEY ("paymentId") REFERENCES "CustomerPayment"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "CustomerPaymentApplication" ADD CONSTRAINT "CustomerPaymentApplication_invoiceId_fkey" FOREIGN KEY ("invoiceId") REFERENCES "CustomerInvoice"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "SupplierPayment" ADD CONSTRAINT "SupplierPayment_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "SupplierPayment" ADD CONSTRAINT "SupplierPayment_supplierId_fkey" FOREIGN KEY ("supplierId") REFERENCES "Supplier"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "SupplierPayment" ADD CONSTRAINT "SupplierPayment_journalId_fkey" FOREIGN KEY ("journalId") REFERENCES "JournalEntry"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "SupplierPaymentApplication" ADD CONSTRAINT "SupplierPaymentApplication_paymentId_fkey" FOREIGN KEY ("paymentId") REFERENCES "SupplierPayment"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "SupplierPaymentApplication" ADD CONSTRAINT "SupplierPaymentApplication_invoiceId_fkey" FOREIGN KEY ("invoiceId") REFERENCES "SupplierInvoice"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "StockMovement" ADD CONSTRAINT "StockMovement_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "StockMovement" ADD CONSTRAINT "StockMovement_itemId_fkey" FOREIGN KEY ("itemId") REFERENCES "Item"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "EinvoiceConfig" ADD CONSTRAINT "EinvoiceConfig_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "EinvoiceSubmission" ADD CONSTRAINT "EinvoiceSubmission_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "EinvoiceSubmission" ADD CONSTRAINT "EinvoiceSubmission_invoiceId_fkey" FOREIGN KEY ("invoiceId") REFERENCES "CustomerInvoice"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "EinvoiceSubmission" ADD CONSTRAINT "EinvoiceSubmission_creditNoteId_fkey" FOREIGN KEY ("creditNoteId") REFERENCES "CreditNote"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "BankAccount" ADD CONSTRAINT "BankAccount_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "BankReconciliation" ADD CONSTRAINT "BankReconciliation_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "BankReconciliation" ADD CONSTRAINT "BankReconciliation_bankAccountId_fkey" FOREIGN KEY ("bankAccountId") REFERENCES "BankAccount"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "BankStatementLine" ADD CONSTRAINT "BankStatementLine_reconciliationId_fkey" FOREIGN KEY ("reconciliationId") REFERENCES "BankReconciliation"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "CreditNote" ADD CONSTRAINT "CreditNote_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "CreditNote" ADD CONSTRAINT "CreditNote_customerId_fkey" FOREIGN KEY ("customerId") REFERENCES "Customer"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "CreditNote" ADD CONSTRAINT "CreditNote_invoiceId_fkey" FOREIGN KEY ("invoiceId") REFERENCES "CustomerInvoice"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "CreditNoteLine" ADD CONSTRAINT "CreditNoteLine_creditNoteId_fkey" FOREIGN KEY ("creditNoteId") REFERENCES "CreditNote"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "CreditNoteLine" ADD CONSTRAINT "CreditNoteLine_itemId_fkey" FOREIGN KEY ("itemId") REFERENCES "Item"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "CreditNoteLine" ADD CONSTRAINT "CreditNoteLine_taxCodeId_fkey" FOREIGN KEY ("taxCodeId") REFERENCES "TaxCode"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "DebitNote" ADD CONSTRAINT "DebitNote_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "DebitNote" ADD CONSTRAINT "DebitNote_supplierId_fkey" FOREIGN KEY ("supplierId") REFERENCES "Supplier"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "DebitNote" ADD CONSTRAINT "DebitNote_invoiceId_fkey" FOREIGN KEY ("invoiceId") REFERENCES "SupplierInvoice"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "DebitNoteLine" ADD CONSTRAINT "DebitNoteLine_debitNoteId_fkey" FOREIGN KEY ("debitNoteId") REFERENCES "DebitNote"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "DebitNoteLine" ADD CONSTRAINT "DebitNoteLine_itemId_fkey" FOREIGN KEY ("itemId") REFERENCES "Item"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "DebitNoteLine" ADD CONSTRAINT "DebitNoteLine_taxCodeId_fkey" FOREIGN KEY ("taxCodeId") REFERENCES "TaxCode"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "RecurringInvoice" ADD CONSTRAINT "RecurringInvoice_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "RecurringInvoice" ADD CONSTRAINT "RecurringInvoice_customerId_fkey" FOREIGN KEY ("customerId") REFERENCES "Customer"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "RecurringInvoiceLine" ADD CONSTRAINT "RecurringInvoiceLine_recurringId_fkey" FOREIGN KEY ("recurringId") REFERENCES "RecurringInvoice"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "RecurringInvoiceLine" ADD CONSTRAINT "RecurringInvoiceLine_itemId_fkey" FOREIGN KEY ("itemId") REFERENCES "Item"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "RecurringInvoiceLine" ADD CONSTRAINT "RecurringInvoiceLine_taxCodeId_fkey" FOREIGN KEY ("taxCodeId") REFERENCES "TaxCode"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "AuditLog" ADD CONSTRAINT "AuditLog_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "AuditLog" ADD CONSTRAINT "AuditLog_userId_fkey" FOREIGN KEY ("userId") REFERENCES "User"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "AtlasFinanceDocumentNumber" ADD CONSTRAINT "AtlasFinanceDocumentNumber_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "AtlasFinanceDocumentNumber" ADD CONSTRAINT "AtlasFinanceDocumentNumber_branchId_fkey" FOREIGN KEY ("branchId") REFERENCES "AtlasBranch"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TravelPackage" ADD CONSTRAINT "TravelPackage_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TravelPackageInvoiceComponent" ADD CONSTRAINT "TravelPackageInvoiceComponent_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TravelPackageInvoiceComponent" ADD CONSTRAINT "TravelPackageInvoiceComponent_packageId_fkey" FOREIGN KEY ("packageId") REFERENCES "TravelPackage"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TravelDeparture" ADD CONSTRAINT "TravelDeparture_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TravelDeparture" ADD CONSTRAINT "TravelDeparture_packageId_fkey" FOREIGN KEY ("packageId") REFERENCES "TravelPackage"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TravelCustomer" ADD CONSTRAINT "TravelCustomer_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TravelEnquiry" ADD CONSTRAINT "TravelEnquiry_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TravelEnquiry" ADD CONSTRAINT "TravelEnquiry_assignedToUserId_fkey" FOREIGN KEY ("assignedToUserId") REFERENCES "User"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TravelItineraryDay" ADD CONSTRAINT "TravelItineraryDay_packageId_fkey" FOREIGN KEY ("packageId") REFERENCES "TravelPackage"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TravelBooking" ADD CONSTRAINT "TravelBooking_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TravelBooking" ADD CONSTRAINT "TravelBooking_customerId_fkey" FOREIGN KEY ("customerId") REFERENCES "TravelCustomer"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TravelBooking" ADD CONSTRAINT "TravelBooking_packageId_fkey" FOREIGN KEY ("packageId") REFERENCES "TravelPackage"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TravelBooking" ADD CONSTRAINT "TravelBooking_departureId_fkey" FOREIGN KEY ("departureId") REFERENCES "TravelDeparture"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TravelBooking" ADD CONSTRAINT "TravelBooking_enquiryId_fkey" FOREIGN KEY ("enquiryId") REFERENCES "TravelEnquiry"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TravelBooking" ADD CONSTRAINT "TravelBooking_salesUserId_fkey" FOREIGN KEY ("salesUserId") REFERENCES "User"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TourCostSheet" ADD CONSTRAINT "TourCostSheet_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TourCostSheet" ADD CONSTRAINT "TourCostSheet_departureId_fkey" FOREIGN KEY ("departureId") REFERENCES "TravelDeparture"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TourCostComponent" ADD CONSTRAINT "TourCostComponent_costSheetId_fkey" FOREIGN KEY ("costSheetId") REFERENCES "TourCostSheet"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TourAllotment" ADD CONSTRAINT "TourAllotment_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TourAllotment" ADD CONSTRAINT "TourAllotment_departureId_fkey" FOREIGN KEY ("departureId") REFERENCES "TravelDeparture"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TravelBookingPayment" ADD CONSTRAINT "TravelBookingPayment_bookingId_fkey" FOREIGN KEY ("bookingId") REFERENCES "TravelBooking"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TravelUnallocatedDeposit" ADD CONSTRAINT "TravelUnallocatedDeposit_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TravelUnallocatedDeposit" ADD CONSTRAINT "TravelUnallocatedDeposit_customerId_fkey" FOREIGN KEY ("customerId") REFERENCES "TravelCustomer"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TravelUnallocatedDeposit" ADD CONSTRAINT "TravelUnallocatedDeposit_bookingId_fkey" FOREIGN KEY ("bookingId") REFERENCES "TravelBooking"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TravelQuoteRevision" ADD CONSTRAINT "TravelQuoteRevision_bookingId_fkey" FOREIGN KEY ("bookingId") REFERENCES "TravelBooking"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TravelDepositAllocation" ADD CONSTRAINT "TravelDepositAllocation_depositId_fkey" FOREIGN KEY ("depositId") REFERENCES "TravelUnallocatedDeposit"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TravelDepositAllocation" ADD CONSTRAINT "TravelDepositAllocation_bookingId_fkey" FOREIGN KEY ("bookingId") REFERENCES "TravelBooking"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TravelDepositAllocation" ADD CONSTRAINT "TravelDepositAllocation_financePaymentApplicationId_fkey" FOREIGN KEY ("financePaymentApplicationId") REFERENCES "CustomerPaymentApplication"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TravelPassenger" ADD CONSTRAINT "TravelPassenger_bookingId_fkey" FOREIGN KEY ("bookingId") REFERENCES "TravelBooking"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TravelPassenger" ADD CONSTRAINT "TravelPassenger_roomId_fkey" FOREIGN KEY ("roomId") REFERENCES "TravelRoom"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TravelRoom" ADD CONSTRAINT "TravelRoom_departureId_fkey" FOREIGN KEY ("departureId") REFERENCES "TravelDeparture"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TourSupplierBillMatch" ADD CONSTRAINT "TourSupplierBillMatch_departureId_fkey" FOREIGN KEY ("departureId") REFERENCES "TravelDeparture"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TourSupplierBillMatch" ADD CONSTRAINT "TourSupplierBillMatch_componentId_fkey" FOREIGN KEY ("componentId") REFERENCES "TourCostComponent"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TourSupplierBillMatch" ADD CONSTRAINT "TourSupplierBillMatch_supplierInvoiceId_fkey" FOREIGN KEY ("supplierInvoiceId") REFERENCES "SupplierInvoice"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TravelWhatsAppMessage" ADD CONSTRAINT "TravelWhatsAppMessage_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TravelWhatsAppMessage" ADD CONSTRAINT "TravelWhatsAppMessage_bookingId_fkey" FOREIGN KEY ("bookingId") REFERENCES "TravelBooking"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "WhatsAppNumberMapping" ADD CONSTRAINT "WhatsAppNumberMapping_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "WhatsAppNumberMapping" ADD CONSTRAINT "WhatsAppNumberMapping_assignedStaffId_fkey" FOREIGN KEY ("assignedStaffId") REFERENCES "User"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TravelConversation" ADD CONSTRAINT "TravelConversation_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TravelConversation" ADD CONSTRAINT "TravelConversation_mappingId_fkey" FOREIGN KEY ("mappingId") REFERENCES "WhatsAppNumberMapping"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TravelConversation" ADD CONSTRAINT "TravelConversation_enquiryId_fkey" FOREIGN KEY ("enquiryId") REFERENCES "TravelEnquiry"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TravelConversation" ADD CONSTRAINT "TravelConversation_assignedToUserId_fkey" FOREIGN KEY ("assignedToUserId") REFERENCES "User"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TravelCommunicationLog" ADD CONSTRAINT "TravelCommunicationLog_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES "AccountBook"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TravelCommunicationLog" ADD CONSTRAINT "TravelCommunicationLog_conversationId_fkey" FOREIGN KEY ("conversationId") REFERENCES "TravelConversation"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TravelCommunicationLog" ADD CONSTRAINT "TravelCommunicationLog_enquiryId_fkey" FOREIGN KEY ("enquiryId") REFERENCES "TravelEnquiry"("id") ON DELETE SET NULL ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "TravelCommunicationLog" ADD CONSTRAINT "TravelCommunicationLog_createdByUserId_fkey" FOREIGN KEY ("createdByUserId") REFERENCES "User"("id") ON DELETE SET NULL ON UPDATE CASCADE;
