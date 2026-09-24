#!/bin/bash

# Colors for output
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
NC='\033[0m' # No Color

echo -e "${GREEN}🔍 Shorts Search Server Startup${NC}\n"

# Check if Node.js is installed
if ! command -v node &> /dev/null; then
    echo -e "${RED}❌ Node.js is not installed${NC}"
    echo "Please install Node.js from https://nodejs.org/"
    exit 1
fi

NODE_VERSION=$(node -v)
echo -e "${GREEN}✓${NC} Node.js ${NODE_VERSION} found"

# Check if npm is installed
if ! command -v npm &> /dev/null; then
    echo -e "${RED}❌ npm is not installed${NC}"
    exit 1
fi

NPM_VERSION=$(npm -v)
echo -e "${GREEN}✓${NC} npm ${NPM_VERSION} found"

# Check if AWS credentials are configured
if [ ! -f ~/.aws/credentials ]; then
    echo -e "${YELLOW}⚠️  AWS credentials not found at ~/.aws/credentials${NC}"
    echo "Please configure your AWS credentials first."
    echo "Documentation: https://docs.aws.amazon.com/cli/latest/userguide/cli-configure-files.html"
    exit 1
fi

echo -e "${GREEN}✓${NC} AWS credentials found"

# Check if dropbox-sync profile exists
if ! grep -q "\\[dropbox-sync\\]" ~/.aws/credentials; then
    echo -e "${YELLOW}⚠️  AWS profile 'dropbox-sync' not found${NC}"
    echo "Available profiles:"
    grep "^\\[" ~/.aws/credentials | tr -d '[]'
fi

# Install dependencies if node_modules doesn't exist
if [ ! -d "node_modules" ]; then
    echo -e "\n${YELLOW}📦 Installing dependencies...${NC}"
    npm install
    
    if [ $? -ne 0 ]; then
        echo -e "${RED}❌ Failed to install dependencies${NC}"
        exit 1
    fi
    echo -e "${GREEN}✓${NC} Dependencies installed"
else
    echo -e "${GREEN}✓${NC} Dependencies already installed"
fi

# Start the server
echo -e "\n${GREEN}🚀 Starting Shorts Search Server...${NC}\n"
npm start
